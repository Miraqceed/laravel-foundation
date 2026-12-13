<?php

/*
 * お知らせの画面の部品をブラウザで確かめるための、使い捨ての testbench のアプリ（php -S の入口）。
 *   PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8131 tests/Browser/app/server.php
 *
 * - どの応答にも厳しい CSP（インラインのスクリプト・<style>・nonce なし）を付ける
 * - 利用者は作り物の id 1（運営の画面の Gate も id 1 だけを許す）。クッキー __test_user（暗号にしない生の値）で別の id にできる
 *   （同じタブのログアウト・ログインの代わり。GET /__test/viewer-mark?as=N はその人の印 viewer を返す）
 * - 画面には <meta name="csrf-token"> を置かない（部品は XSRF-TOKEN のクッキーから送る）
 * - GET /__test/reset で表を作り直し、作り物のお知らせを3件入れる（試験の前ごとに呼ぶ）
 */

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Miraqceed\Foundation\Announcements\Announcement;
use Miraqceed\Foundation\Announcements\Announcements;
use Miraqceed\Foundation\FoundationServiceProvider;
use Miraqceed\Foundation\Tests\Support\AnnouncementReader;
use Orchestra\Testbench\Foundation\Application;

require __DIR__.'/../../../vendor/autoload.php';

const BROWSER_CSP = "default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'; img-src 'self'; form-action 'self'; base-uri 'none'; object-src 'none'; frame-ancestors 'none'";

final class BrowserTestApplication extends Application
{
    public static function database(): string
    {
        return sys_get_temp_dir().'/foundation-announcements-browser-'.($_SERVER['SERVER_PORT'] ?? '0').'.sqlite';
    }

    protected function resolveApplicationConfiguration($app)
    {
        parent::resolveApplicationConfiguration($app);
        $config = $app['config'];
        $config->set('app.key', 'base64:'.base64_encode(str_repeat('b', 32)));
        $config->set('app.debug', true);
        $config->set('app.locale', 'ja');
        $config->set('app.timezone', 'UTC');
        $config->set('database.default', 'sqlite');
        $config->set('database.connections.sqlite.database', self::database());
        $config->set('session.driver', 'cookie');
        $config->set('foundation.announcements.enabled', true);
        $config->set('foundation.announcements.timezone', 'Asia/Tokyo');
        $config->set('auth.guards.browser', ['driver' => 'browser']);
        $config->set('auth.defaults.guard', 'browser');
    }
}

if (! file_exists(BrowserTestApplication::database())) {
    touch(BrowserTestApplication::database());
}

$app = BrowserTestApplication::create(
    basePath: null,
    options: ['extra' => ['providers' => [FoundationServiceProvider::class], 'dont-discover' => ['*']]],
);

// EncryptCookies は要求の中のクッキーだけを書き換えるので、生の値は $_COOKIE から読む
Auth::viaRequest('browser', fn () => AnnouncementReader::withId(max(1, (int) ($_COOKIE['__test_user'] ?? 1))));
Gate::define('foundation.announcements.manage', fn ($user) => (int) $user->getAuthIdentifier() === 1);

Route::get('/__test/reset', function () {
    Artisan::call('migrate:fresh', ['--force' => true]);
    $now = CarbonImmutable::now('UTC');
    $row = fn (array $attributes) => Announcement::create([
        'status' => Announcement::PUBLISHED,
        'starts_at' => $now->subDay()->format('Y-m-d H:i:s'),
        'ends_at' => $now->addDays(7)->format('Y-m-d H:i:s'),
        ...$attributes,
    ]);
    $row(['title' => '新しい機能のお知らせ（作り物）', 'body' => 'ふつうのお知らせです。', 'important' => false]);
    $row(['title' => '2つ目の重要なお知らせ（作り物）', 'body' => '', 'important' => true]);
    $row(['title' => '保守のお知らせ（作り物）', 'body' => "22時から止まります。\n[詳しく](https://example.com/maintenance)", 'important' => true]);

    return response('reset', 200, ['Content-Type' => 'text/plain']);
});

// $viewer を渡すと、ベルと帯に属性 viewer（利用者の印）を付ける
$page = fn (string $head, ?string $viewer = null) => Blade::render(<<<'BLADE'
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="utf-8">
<title>お知らせの部品の試験</title>
<link rel="stylesheet" href="/__test/page.css">
{!! $head !!}
</head>
<body>
<header class="site"><a href="/__test/page">ホーム</a> <foundation-announcement-bell @if ($viewer !== null) viewer="{{ $viewer }}" @endif></foundation-announcement-bell></header>
<main>
<foundation-announcement-banner @if ($viewer !== null) viewer="{{ $viewer }}" @endif></foundation-announcement-banner>
<button type="button" id="after">帯の後のボタン</button>
</main>
</body>
</html>
BLADE, ['head' => $head, 'viewer' => $viewer]);

Route::middleware('web')->get('/__test/page', fn () => $page(Blade::render('@foundationAnnouncements')));

// ベルと帯に、今の利用者の印 viewer を付けた画面
Route::middleware('web')->get('/__test/viewer-page', fn () => $page(Blade::render('@foundationAnnouncements'), app(Announcements::class)->viewer(Auth::user())));

Route::get('/__test/viewer-mark', fn (Illuminate\Http\Request $request) => response(
    app(Announcements::class)->viewer(AnnouncementReader::withId(max(1, (int) $request->query('as', '1')))),
    200,
    ['Content-Type' => 'text/plain'],
));

// スクリプトのタグを2つ（違う id）置いた画面。モジュールは2回評価されるが、タグの登録は1回だけ
Route::middleware('web')->get('/__test/two-tags', function () use ($page) {
    $tag = Blade::render('@foundationAnnouncements');

    return $page($tag."\n".preg_replace('/\?id=[0-9a-f]+/', '?id=000000000000', $tag, 1));
});

// アプリの CSS（CSS の変数で部品の色を決める）
Route::get('/__test/page.css', fn () => response(
    ":root { --foundation-announcement-accent: rgb(10, 120, 30); }\nbody { font-family: sans-serif; margin: 16px; }\nheader.site { display: flex; gap: 16px; align-items: center; justify-content: space-between; margin-bottom: 16px; }\n",
    200,
    ['Content-Type' => 'text/css; charset=utf-8'],
));

$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$request = Illuminate\Http\Request::capture();
$response = $kernel->handle($request);
$response->headers->set('Content-Security-Policy', BROWSER_CSP);
$response->send();
$kernel->terminate($request, $response);
