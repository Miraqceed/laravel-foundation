<?php

namespace Miraqceed\Foundation\Tests\Feature\Announcements;

use Miraqceed\Foundation\Tests\Support\AnnouncementReader;
use Miraqceed\Foundation\Tests\Support\RefreshesAnnouncementDatabase;
use Miraqceed\Foundation\Tests\TestCase;

/** 中間処理と経路の頭は設定で替えられる（アプリが自分のガードを並べる） */
class ReaderApiMiddlewareTest extends TestCase
{
    use RefreshesAnnouncementDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('foundation.announcements.enabled', true);
        // 回数の制限（throttle）が使うキャッシュ。試しの DB に cache の表を作らない
        $app['config']->set('cache.default', 'array');
        $app['config']->set('foundation.announcements.path', 'notices-api');
        $app['config']->set('foundation.announcements.middleware', ['web', 'auth:members']);
        $app['config']->set('auth.guards.members', ['driver' => 'session', 'provider' => 'users']);
    }

    public function test_the_configured_guard_decides_the_reader(): void
    {
        $this->actingAs(AnnouncementReader::withId(1))->get('/notices-api')->assertStatus(401);
        $this->actingAs(AnnouncementReader::withId(1), 'members')->get('/notices-api')->assertOk();
        $this->get('/foundation/announcements')->assertNotFound();
    }
}
