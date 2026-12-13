<?php

namespace Miraqceed\Foundation\Tests\Feature\Announcements;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Miraqceed\Foundation\Tests\Support\AnnouncementReader;
use Miraqceed\Foundation\Tests\Support\RefreshesAnnouncementDatabase;
use Miraqceed\Foundation\Tests\TestCase;

/** 運営の画面の中間処理はアプリが並べ、パッケージは最後に can: を必ず追加する（設定で解除できない） */
class AdminGuardTest extends TestCase
{
    use RefreshesAnnouncementDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('foundation.announcements.enabled', true);
        $app['config']->set('foundation.announcements.admin.path', 'ops/notices');
        $app['config']->set('foundation.announcements.admin.middleware', ['web', 'auth:admin']);
        $app['config']->set('auth.guards.admin', ['driver' => 'session', 'provider' => 'users']);
    }

    public function test_the_gate_is_always_added_after_the_app_middleware(): void
    {
        $middleware = Route::getRoutes()->getByName('foundation.announcements.admin.index')->gatherMiddleware();

        $this->assertSame(['web', 'auth:admin', 'can:foundation.announcements.manage'], $middleware);
    }

    public function test_the_gate_judges_the_user_of_the_admin_guard(): void
    {
        $seen = null;
        Gate::define('foundation.announcements.manage', function ($user) use (&$seen) {
            $seen = $user;

            return true;
        });

        $this->actingAs(AnnouncementReader::withId(9), 'admin')->get('/ops/notices')->assertOk();

        $this->assertSame(9, $seen?->getAuthIdentifier());
    }
}
