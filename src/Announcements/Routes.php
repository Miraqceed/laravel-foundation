<?php

namespace Miraqceed\Foundation\Announcements;

use Illuminate\Support\Facades\Route;
use Miraqceed\Foundation\Announcements\Http\AdminController;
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

        // 運営の画面。アプリの入口の守りの後に、パッケージが必ず Gate を追加する（設定で解除できない）
        $admin = trim((string) config('foundation.announcements.admin.path', 'foundation/announcements-admin'), '/');
        $id = '[0-9A-Za-z]{26}';
        Route::prefix($admin)
            ->middleware([...(array) config('foundation.announcements.admin.middleware', []), 'can:'.Announcements::GATE])
            ->name('foundation.announcements.admin.')
            ->group(function () use ($id): void {
                Route::get('/', [AdminController::class, 'index'])->name('index');
                Route::get('create', [AdminController::class, 'create'])->name('create');
                Route::post('/', [AdminController::class, 'store'])->name('store');
                // 編集のフォーム（_method=PUT）からも呼ばれる
                Route::match(['post', 'put'], 'preview', [AdminController::class, 'preview'])->name('preview');
                Route::get('{announcement}/edit', [AdminController::class, 'edit'])->where('announcement', $id)->name('edit');
                Route::put('{announcement}', [AdminController::class, 'update'])->where('announcement', $id)->name('update');
                Route::post('{announcement}/end', [AdminController::class, 'end'])->where('announcement', $id)->name('end');
                Route::get('{announcement}/delete', [AdminController::class, 'delete'])->where('announcement', $id)->name('delete');
                Route::delete('{announcement}', [AdminController::class, 'destroy'])->where('announcement', $id)->name('destroy');
            });
    }
}
