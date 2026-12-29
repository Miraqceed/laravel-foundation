<?php

namespace Miraqceed\Foundation\Announcements;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Support\Str;

/**
 * 運営が書くお知らせ。外へ出す id は public_id（ULID）。時刻の列は UTC の文字列（datetime に型づけしない。
 * アプリの時間帯の時刻と読まれる）。見せる判定は Announcements::visible() の1か所で行う。
 * 終了から keep_days 日を過ぎた行を model:prune で消す（アプリが schedule に追加する）：
 * Schedule::command('model:prune', ['--model' => [Announcement::class, AnnouncementRead::class]])->daily();
 *
 * @property int $id
 * @property string $public_id
 * @property string $title
 * @property string $body
 * @property bool $important
 * @property string $audience
 * @property string $status
 * @property string $starts_at UTC
 * @property string $ends_at UTC
 * @property string $created_at UTC
 * @property string $updated_at UTC
 */
class Announcement extends Model
{
    use Prunable;

    public const TABLE = 'foundation_announcements';

    public const DRAFT = 'draft';

    public const PUBLISHED = 'published';

    public const AUDIENCE_ALL = 'all';

    public $timestamps = false;

    protected $table = self::TABLE;

    protected $guarded = [];

    protected $casts = ['important' => 'boolean'];

    protected static function booted(): void
    {
        static::creating(function (self $announcement): void {
            $announcement->public_id ??= (string) Str::ulid();
            $announcement->audience ??= self::AUDIENCE_ALL;
            $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');
            $announcement->created_at ??= $now;
            $announcement->updated_at ??= $now;
        });
    }

    /** 運営の画面の状態：draft（下書き）・scheduled（公開予定）・live（公開中）・ended（終了） */
    public function stateAt(CarbonInterface $now): string
    {
        if ($this->status !== self::PUBLISHED) {
            return 'draft';
        }
        $at = CarbonImmutable::instance($now)->utc()->format('Y-m-d H:i:s');
        if ($at < $this->starts_at) {
            return 'scheduled';
        }

        return $at < $this->ends_at ? 'live' : 'ended';
    }

    /** 終了から keep_days 日（既定 365）を過ぎた行。null なら消さない */
    public function prunable(): Builder
    {
        $days = config('foundation.announcements.keep_days');
        if ($days === null) {
            return static::query()->whereRaw('1 = 0');
        }
        $cutoff = CarbonImmutable::now('UTC')->subDays(max(0, (int) $days))->format('Y-m-d H:i:s');

        return static::query()->where('ends_at', '<', $cutoff);
    }

    /** お知らせを消すときに、その既読・閉じた印も消す */
    protected function pruning(): void
    {
        AnnouncementRead::query()->where('announcement_key', $this->public_id)->delete();
    }
}
