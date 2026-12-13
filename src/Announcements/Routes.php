<?php

namespace Miraqceed\Foundation\Announcements;

use Illuminate\Support\Facades\Route;
use Miraqceed\Foundation\Announcements\Http\AssetController;
use Miraqceed\Foundation\Announcements\Http\JsonOnly;
use Miraqceed\Foundation\Announcements\Http\ReaderController;

/** お知らせの経路（foundation.announcements.enabled が真のときだけ、プロバイダーが登録する） */
final class Routes
{
    public static function register(): void
    {
        $path = trim((string) config('foundation.announcements.path', 'foundation/announcements'), '/');

        // 部品のファイル。中間処理を付けない（セッション・クッキーを作らない）
        Route::get($path.'/assets/{file}', AssetController::class)
            ->where('file', '[A-Za-z0-9._-]+')
            ->name('foundation.announcements.asset');

        Route::prefix($path)
            ->middleware([JsonOnly::class, ...(array) config('foundation.announcements.middleware', [])])
            ->name('foundation.announcements.')
            ->group(function (): void {
                Route::get('/', [ReaderController::class, 'index'])->name('index');
                Route::post('read', [ReaderController::class, 'read'])->name('read');
                Route::post('{id}/dismiss', [ReaderController::class, 'dismiss'])->where('id', '[0-9A-Za-z]{1,64}')->name('dismiss');
            });
    }
}
