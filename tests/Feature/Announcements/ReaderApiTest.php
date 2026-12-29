<?php

namespace Miraqceed\Foundation\Tests\Feature\Announcements;

use Carbon\CarbonImmutable;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Support\Facades\DB;
use Miraqceed\Foundation\Announcements\Announcement;
use Miraqceed\Foundation\Announcements\AnnouncementRead;
use Miraqceed\Foundation\Tests\Support\AnnouncementReader;
use Miraqceed\Foundation\Tests\Support\CreatesAnnouncements;
use Miraqceed\Foundation\Tests\Support\RefreshesAnnouncementDatabase;
use Miraqceed\Foundation\Tests\TestCase;

/** 利用者の API：JSON だけ・no-store・ログインしていなければ 401 の JSON・CSRF・見せていない id は同じ 404 */
class ReaderApiTest extends TestCase
{
    use CreatesAnnouncements;
    use RefreshesAnnouncementDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('foundation.announcements.enabled', true);
        // 回数の制限（throttle）が使うキャッシュ。試しの DB に cache の表を作らない
        $app['config']->set('cache.default', 'array');
        $app['config']->set('app.locale', 'ja');
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-03-15 00:00:00', 'UTC'));
    }

    public function test_the_list_is_json_with_no_store(): void
    {
        $announcement = $this->announcement(['title' => '保守のお知らせ']);

        $response = $this->actingAs(AnnouncementReader::withId(1))->get('/foundation/announcements');

        $response->assertOk();
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $response->assertJsonPath('v', 1);
        $response->assertJsonPath('unread', 1);
        $response->assertJsonPath('items.0.id', $announcement->public_id);
        $response->assertJsonPath('items.0.title', '保守のお知らせ');
        $response->assertJsonPath('labels.bell', 'お知らせ');
        $this->assertSame(['id', 'title', 'body', 'important', 'date', 'read', 'dismissed'], array_keys($response->json('items.0')));
    }

    public function test_a_guest_gets_a_json_401_without_a_redirect(): void
    {
        foreach ([
            $this->get('/foundation/announcements'),
            $this->post('/foundation/announcements/read', ['ids' => ['x']]),
            $this->post('/foundation/announcements/01JF3Z0000000000000000000Z/dismiss'),
        ] as $response) {
            $response->assertStatus(401);
            $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        }
    }

    public function test_a_post_without_a_csrf_token_is_419_and_the_xsrf_header_passes(): void
    {
        // Laravel は試しの中で CSRF の確認を飛ばすので、本番の扱いにする
        $this->app->detectEnvironment(fn () => 'production');
        $announcement = $this->announcement();
        $reader = AnnouncementReader::withId(1);

        $this->actingAs($reader)->post('/foundation/announcements/read', ['ids' => [$announcement->public_id]])->assertStatus(419);
        $this->assertSame(0, DB::table(AnnouncementRead::TABLE)->count());

        $token = 'csrf-token-for-the-test-0000000000000000';
        $this->withSession(['_token' => $token])
            ->withHeader('X-XSRF-TOKEN', encrypt(CookieValuePrefix::create('XSRF-TOKEN', app('encrypter')->getKey()).$token, serialize: false))
            ->actingAs($reader)
            ->post('/foundation/announcements/read', ['ids' => [$announcement->public_id]])
            ->assertNoContent();
    }

    public function test_read_marks_the_visible_ids_and_skips_the_others(): void
    {
        $live = $this->announcement();
        $draft = $this->announcement(['status' => Announcement::DRAFT]);
        $reader = AnnouncementReader::withId(1);

        $this->actingAs($reader)->postJson('/foundation/announcements/read', ['ids' => [$live->public_id, $draft->public_id]])->assertNoContent();

        $this->assertSame([$live->public_id], DB::table(AnnouncementRead::TABLE)->pluck('announcement_key')->all());
    }

    public function test_read_with_only_hidden_ids_is_404(): void
    {
        $draft = $this->announcement(['status' => Announcement::DRAFT]);

        $this->actingAs(AnnouncementReader::withId(1))
            ->postJson('/foundation/announcements/read', ['ids' => [$draft->public_id, '01JF3Z0000000000000000000Z']])
            ->assertNotFound();
    }

    public function test_read_validates_the_ids(): void
    {
        $reader = AnnouncementReader::withId(1);
        $ids = array_map(fn (int $i) => sprintf('01JF3Z%020d', $i), range(1, 51));

        foreach ([[], ['ids' => 'x'], ['ids' => []], ['ids' => $ids], ['ids' => [['nested']]], ['ids' => [123]]] as $body) {
            $this->actingAs($reader)->postJson('/foundation/announcements/read', $body)->assertUnprocessable();
        }
        $this->actingAs($reader)->postJson('/foundation/announcements/read', ['ids' => array_slice($ids, 0, 50)])->assertNotFound();
    }

    public function test_dismiss_answers_the_same_404_for_every_hidden_id(): void
    {
        $live = $this->announcement(['important' => true]);
        $draft = $this->announcement(['status' => Announcement::DRAFT]);
        $ended = $this->announcement(['ends_at' => '2026-03-10 00:00:00']);
        $reader = AnnouncementReader::withId(1);

        $this->actingAs($reader)->postJson("/foundation/announcements/{$live->public_id}/dismiss")->assertNoContent();

        $bodies = [];
        foreach ([$draft->public_id, $ended->public_id, '01JF3Z0000000000000000000Z'] as $id) {
            $response = $this->actingAs($reader)->postJson("/foundation/announcements/{$id}/dismiss");
            $response->assertNotFound();
            $bodies[] = $response->getContent();
        }
        $this->assertCount(1, array_unique($bodies));
        $this->assertSame([$live->public_id], DB::table(AnnouncementRead::TABLE)->whereNotNull('dismissed_at')->pluck('announcement_key')->all());
    }

    public function test_the_labels_follow_the_app_translation_override(): void
    {
        app('translator')->addLines(['announcements.labels.bell' => '運営からのお知らせ'], 'ja', 'foundation');

        $this->actingAs(AnnouncementReader::withId(1))->get('/foundation/announcements')->assertJsonPath('labels.bell', '運営からのお知らせ');
    }

    public function test_the_routes_have_the_documented_names(): void
    {
        $this->assertSame(url('/foundation/announcements'), route('foundation.announcements.index'));
        $this->assertSame(url('/foundation/announcements/read'), route('foundation.announcements.read'));
        $this->assertSame(url('/foundation/announcements/01JF/dismiss'), route('foundation.announcements.dismiss', '01JF'));
    }
}
