<?php

namespace Miraqceed\Foundation\Tests\Feature\Announcements;

use Miraqceed\Foundation\Tests\Support\RefreshesAnnouncementDatabase;
use Miraqceed\Foundation\Tests\TestCase;

/** アプリが中間処理から auth を除いても、ログインしていない要求は 500 でなく 401 の JSON */
class ReaderApiWithoutAuthTest extends TestCase
{
    use RefreshesAnnouncementDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('foundation.announcements.enabled', true);
        $app['config']->set('foundation.announcements.middleware', ['web']);
    }

    public function test_a_guest_gets_401_even_without_the_auth_middleware(): void
    {
        $this->get('/foundation/announcements')->assertStatus(401)->assertHeader('Content-Type', 'application/json');
        $this->post('/foundation/announcements/read', ['ids' => ['x']])->assertStatus(401);
        $this->post('/foundation/announcements/01JF3Z0000000000000000000Z/dismiss')->assertStatus(401);
    }
}
