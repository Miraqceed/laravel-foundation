<?php

namespace Miraqceed\Foundation\Announcements;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Routing\Exceptions\UrlGenerationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;

/**
 * 運営から利用者へのお知らせ（docs/announcements.md）。見せる判定・利用者への答え・人ごとの既読と閉じた印。
 * 時刻は UTC の文字で書いて UTC で比べる（アプリの時間帯・DB の接続の時間帯に左右されない）
 */
class Announcements
{
    /** 運営の画面を開ける人を決める Gate（アプリが定める。定めていなければ誰も開けない） */
    public const GATE = 'foundation.announcements.manage';

    /** 利用者への一覧の件数 */
    public const LIMIT = 20;

    /** 利用者への答えの形の版（部品は知らない鍵を無視する） */
    public const VERSION = 1;

    /** 利用者の印の鍵を APP_KEY から導くときの用途の名前（ほかの部品の鍵と分ける） */
    private const VIEWER_PURPOSE = 'miraqceed/laravel-foundation announcement viewer';

    /** パッケージの経路で返すファイルと、その Content-Type */
    public const ASSETS = [
        'admin.css' => 'text/css; charset=utf-8',
        'announcements.js' => 'text/javascript; charset=utf-8',
        'announcements.css' => 'text/css; charset=utf-8',
    ];

    /** @var array<string, string> ファイルの中身のハッシュ（1つのプロセスで1回だけ読む） */
    private array $hashes = [];

    /**
     * 利用者に見せるお知らせ：公開・開始の時刻を過ぎた・終了の時刻の前・対象が全員。開始の新しい順、同じなら id の大きい順。
     * API・部品・既読の書き込みはすべてここを通る
     *
     * @return Builder<Announcement>
     */
    public function visible(?CarbonInterface $now = null): Builder
    {
        $at = self::utc($now);

        return Announcement::query()
            ->where('status', Announcement::PUBLISHED)
            ->where('starts_at', '<=', $at)
            ->where('ends_at', '>', $at)
            ->where('audience', Announcement::AUDIENCE_ALL)
            ->orderByDesc('starts_at')
            ->orderByDesc('id');
    }

    /**
     * 利用者への答え（GET の JSON。docs/announcements.md の形）
     *
     * @return array{v: int, unread: int, items: list<array<string, mixed>>, labels: array<string, string>}
     */
    public function summaryFor(Authenticatable $user): array
    {
        $reader = Reader::of($user);
        $announcements = $this->visible()->limit(self::LIMIT)->get();
        $marks = $this->marks($reader, $announcements->pluck('public_id')->all());
        $timezone = (string) (config('foundation.announcements.timezone') ?? config('app.timezone') ?? 'UTC');
        $format = (string) trans('foundation::announcements.date_format');
        $appUrl = (string) config('app.url');

        $items = $announcements->map(fn (Announcement $announcement) => [
            'id' => $announcement->public_id,
            'title' => $announcement->title,
            'body' => Body::parse($announcement->body, $appUrl),
            'important' => (bool) $announcement->important,
            'date' => CarbonImmutable::parse($announcement->starts_at, 'UTC')->setTimezone($timezone)->format($format),
            'read' => ($marks[$announcement->public_id]->read_at ?? null) !== null,
            'dismissed' => ($marks[$announcement->public_id]->dismissed_at ?? null) !== null,
        ])->values()->all();

        return [
            'v' => self::VERSION,
            'unread' => count(array_filter($items, fn (array $item) => ! $item['read'])),
            'items' => $items,
            'labels' => (array) trans('foundation::announcements.labels'),
        ];
    }

    /**
     * 見せているお知らせを既読にする。見せていない id（下書き・開始前・終了後・ない id）は飛ばす。
     * 見せているお知らせの数（既に既読だったものを含む）を返す。既読の時刻は最初の1回のまま
     *
     * @param  list<string>  $publicIds
     */
    public function markRead(Authenticatable $user, array $publicIds): int
    {
        $keys = $this->visibleKeys(array_values(array_unique(array_filter($publicIds, 'is_string'))));
        if ($keys === []) {
            return 0;
        }

        $this->write(Reader::of($user), $keys, dismiss: false);

        return count($keys);
    }

    /** 見せているお知らせを閉じる（既読も書く）。見せていなければ偽 */
    public function dismiss(Authenticatable $user, string $publicId): bool
    {
        $keys = $this->visibleKeys([$publicId]);
        if ($keys === []) {
            return false;
        }

        $this->write(Reader::of($user), $keys, dismiss: true);

        return true;
    }

    /** その人の既読・閉じた印をすべて消す（利用者を消すとき。台帳を使わないアプリ向け）。消した行の数を返す */
    public function forgetReader(Authenticatable $user): int
    {
        $reader = Reader::of($user);

        return AnnouncementRead::query()
            ->where('reader_type', $reader->type)
            ->where('reader_id', $reader->id)
            ->delete();
    }

    /**
     * 部品の属性 viewer に渡す利用者の印（docs/announcements.md の「ログアウトのとき」）。部品は、状態を読んだときの印と違う印の要素が
     * 付く・属性が変わると、前の人の状態を捨てて読み直す。中身は既読の行と同じ利用者（種類と鍵）を APP_KEY から導いた鍵で HMAC にした
     * 16進の32字で、メール・id を画面に出さない。ログインしていなければ空の文字（null を返さない：Vue は null の属性を外し、部品が比べなくなる）
     *
     * @throws \RuntimeException app.key が空のとき（鍵のないハッシュは id を総当たりで割り出せる）
     */
    public function viewer(?Authenticatable $user): string
    {
        if ($user === null) {
            return '';
        }

        $secret = config('app.key');
        if (! is_string($secret) || $secret === '') {
            throw new \RuntimeException('お知らせの利用者の印を作れません。APP_KEY（app.key）を設定してください');
        }

        $reader = Reader::of($user);

        return substr(hash_hmac('sha256', $reader->type."\n".$reader->id, hash_hkdf('sha256', $secret, 32, self::VIEWER_PURPOSE)), 0, 32);
    }

    /**
     * 運営の画面の一番上の、アプリの管理画面へ戻る帯のリンク（docs/announcements.md の「運営の画面」）。帯を出さないなら null。
     *
     * - back_route（ルート名。引数の要らない経路）があればそれを解き、back_url は見ない
     * - back_url は Body::allowedUrl() を通るもの（https: の URL か、/ で始まり // で始まらない道）だけ
     * - 不正な値なら帯を出さず、鍵の名前と理由だけを warning のログに残す（値は書かない）。運営の画面は今までどおり使える
     * - 文字は back_label。空なら翻訳 foundation::announcements.admin.back_to_app
     *
     * @return array{url: string, label: string}|null
     */
    public function adminBackLink(): ?array
    {
        $route = config('foundation.announcements.admin.back_route');
        $url = config('foundation.announcements.admin.back_url');

        if ($route !== null && $route !== '') {
            $target = $this->backRouteUrl($route);
        } elseif ($url !== null && $url !== '') {
            $target = is_string($url) && Body::allowedUrl($url)
                ? $url
                : $this->rejectBack('back_url', 'https:// で始まる URL か、/ で始まり // で始まらない道ではありません');
        } else {
            return null;
        }

        if ($target === null) {
            return null;
        }

        $label = config('foundation.announcements.admin.back_label');

        return [
            'url' => $target,
            'label' => is_string($label) && $label !== '' ? $label : (string) __('foundation::announcements.admin.back_to_app'),
        ];
    }

    private function backRouteUrl(mixed $route): ?string
    {
        if (! is_string($route) || ! Route::has($route)) {
            return $this->rejectBack('back_route', '名前の経路がありません');
        }

        try {
            return route($route);
        } catch (UrlGenerationException) {
            return $this->rejectBack('back_route', '経路に引数が要ります');
        }
    }

    private function rejectBack(string $key, string $reason): null
    {
        Log::warning("foundation.announcements.admin.{$key}: 設定の値が使えないため、運営の画面の戻る帯を出しません", ['reason' => $reason]);

        return null;
    }

    /**
     * 画面の部品のスクリプトのタグ（@foundationAnnouncements と同じ）。<head> に1回置く。
     * 部品は data-endpoint の API を呼び、data-css の CSS を Shadow DOM の中の <link> で読む。
     * アプリの CSP の nonce（Vite::cspNonce()。パッケージの CSP の要求ではその nonce）があれば付ける。
     * 無効なら（経路がなければ）何も出さない
     */
    public function scripts(): HtmlString
    {
        if (! config('foundation.announcements.enabled') || ! Route::has('foundation.announcements.asset')) {
            return new HtmlString('');
        }

        $path = trim((string) config('foundation.announcements.path', 'foundation/announcements'), '/');
        $attributes = 'type="module" src="'.e($this->assetUrl('announcements.js')).'"'
            .' data-foundation-announcements data-endpoint="'.e(url($path)).'"'
            .' data-css="'.e($this->assetUrl('announcements.css')).'"';
        $nonce = Vite::cspNonce();
        if (is_string($nonce) && $nonce !== '') {
            $attributes .= ' nonce="'.e($nonce).'"';
        }

        return new HtmlString('<script '.$attributes.'></script>');
    }

    /** パッケージのファイルの URL。中身のハッシュ（SHA-1 の先頭12字）を付ける */
    public function assetUrl(string $file): string
    {
        return route('foundation.announcements.asset', ['file' => $file, 'id' => $this->assetHash($file)]);
    }

    public function assetHash(string $file): string
    {
        return $this->hashes[$file] ??= substr(sha1($this->assetContents($file)), 0, 12);
    }

    public function assetContents(string $file): string
    {
        if (! isset(self::ASSETS[$file])) {
            throw new InvalidArgumentException("お知らせの部品のファイルではありません：{$file}");
        }

        return (string) file_get_contents(__DIR__.'/../../resources/announcements/'.$file);
    }

    /**
     * @param  list<string>  $publicIds
     * @return list<string>
     */
    private function visibleKeys(array $publicIds): array
    {
        if ($publicIds === []) {
            return [];
        }

        return $this->visible()->whereIn('public_id', $publicIds)->pluck('public_id')->all();
    }

    /**
     * なければ作る・あれば時刻を書く。同時の要求（2つのタブ）で一意の索引の違反になったら、更新でやり直す
     * （upsert は使わない：MySQL はどの一意の索引でも当てる）
     *
     * @param  list<string>  $keys
     */
    private function write(Reader $reader, array $keys, bool $dismiss): void
    {
        $now = self::utc(null);
        $existing = $this->marks($reader, $keys);

        foreach ($keys as $key) {
            if (! isset($existing[$key])) {
                try {
                    DB::transaction(fn () => AnnouncementRead::query()->insert([
                        'announcement_key' => $key,
                        'reader_type' => $reader->type,
                        'reader_id' => $reader->id,
                        'read_at' => $now,
                        'dismissed_at' => $dismiss ? $now : null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]));

                    continue;
                } catch (UniqueConstraintViolationException) {
                    // ほかの要求が先に作った。下の更新で時刻を書く
                }
            }

            $this->stamp($reader, $key, 'read_at', $now);
            if ($dismiss) {
                $this->stamp($reader, $key, 'dismissed_at', $now);
            }
        }
    }

    /** 時刻がまだなければ書く（最初の1回の時刻を残す） */
    private function stamp(Reader $reader, string $key, string $column, string $now): void
    {
        AnnouncementRead::query()
            ->where('announcement_key', $key)
            ->where('reader_type', $reader->type)
            ->where('reader_id', $reader->id)
            ->whereNull($column)
            ->update([$column => $now, 'updated_at' => $now]);
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, AnnouncementRead>
     */
    private function marks(Reader $reader, array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        return AnnouncementRead::query()
            ->where('reader_type', $reader->type)
            ->where('reader_id', $reader->id)
            ->whereIn('announcement_key', $keys)
            ->get()
            ->keyBy('announcement_key')
            ->all();
    }

    private static function utc(?CarbonInterface $now): string
    {
        return CarbonImmutable::instance($now ?? CarbonImmutable::now())->utc()->format('Y-m-d H:i:s');
    }
}
