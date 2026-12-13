<?php

namespace Miraqceed\Foundation\Tests\Feature\Announcements;

use Miraqceed\Foundation\Tests\Support\RefreshesAnnouncementDatabase;
use Miraqceed\Foundation\Tests\TestCase;

/** アプリが中間処理から auth を除いても、Gate を定めていなければ誰も開けない（導入しただけで誰でも開ける状態にしない） */
class AdminWithoutAuthTest extends TestCase
{
    use RefreshesAnnouncementDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('foundation.announcements.enabled', true);
        $app['config']->set('foundation.announcements.admin.middleware', ['web']);
    }

    public function test_a_guest_is_forbidden(): void
    {
        $this->get('/foundation/announcements-admin')->assertForbidden();
        $this->get('/foundation/announcements-admin/create')->assertForbidden();
    }
}
