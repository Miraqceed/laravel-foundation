<?php

namespace Miraqceed\Foundation\Tests\Feature\Announcements;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Miraqceed\Foundation\Announcements\Announcement;
use Miraqceed\Foundation\Announcements\AnnouncementRead;
use Miraqceed\Foundation\Announcements\Announcements;
use Miraqceed\Foundation\Announcements\Events\AnnouncementDeleted;
use Miraqceed\Foundation\Announcements\Events\AnnouncementSaved;
use Miraqceed\Foundation\Tests\Support\AnnouncementReader;
use Miraqceed\Foundation\Tests\Support\CreatesAnnouncements;
use Miraqceed\Foundation\Tests\Support\RefreshesAnnouncementDatabase;
use Miraqceed\Foundation\Tests\TestCase;

/** 運営が書く画面：Gate だけで守る・時間帯の変換・JavaScript なし・インラインに頼らない・出来事 */
class AdminPagesTest extends TestCase
{
    use CreatesAnnouncements;
    use RefreshesAnnouncementDatabase;

    private const ADMIN = '/foundation/announcements-admin';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('foundation.announcements.enabled', true);
        $app['config']->set('foundation.announcements.timezone', 'Asia/Tokyo');
        $app['config']->set('app.locale', 'ja');
        $app['config']->set('app.url', 'https://app.example');
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-03-15 00:30:00', 'UTC'));
    }

    private function allowAdmin(): AnnouncementReader
    {
        Gate::define('foundation.announcements.manage', fn ($user) => (int) $user->getAuthIdentifier() === 9);

        return AnnouncementReader::withId(9);
    }

    /** @param  array<string, mixed>  $overrides */
    private function form(array $overrides = []): array
    {
        return [
            'title' => '保守のお知らせ',
            'body' => '22時から止まります。',
            'important' => '1',
            'starts_at' => '2026-12-20T22:00',
            'ends_at' => '2026-12-21T02:00',
            'status' => Announcement::PUBLISHED,
            ...$overrides,
        ];
    }

    /** インラインに頼らない。プレビューだけは、部品の src 付きのモジュールと、実行されない JSON のデータを許す */
    private function assertNoInlineCode(TestResponse $response, bool $components = false): void
    {
        $html = (string) $response->getContent();
        $this->assertDoesNotMatchRegularExpression(
            $components ? '/<script\b(?! type="module" src="[^"]+"| type="application\/json">)/i' : '/<script\b/i',
            $html,
            'スクリプトがある',
        );
        $this->assertDoesNotMatchRegularExpression('/<style\b/i', $html, '<style> がある');
        $this->assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html, 'style 属性がある');
        $this->assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $html, 'on…= 属性がある');
        $this->assertStringContainsString('<link rel="stylesheet" href="'.e(app(Announcements::class)->assetUrl('admin.css')).'"', $html);
    }

    public function test_every_page_is_403_without_a_gate(): void
    {
        $announcement = $this->announcement();
        $user = AnnouncementReader::withId(9);

        foreach ([
            ['get', self::ADMIN], ['get', self::ADMIN.'/create'], ['post', self::ADMIN],
            ['get', self::ADMIN."/{$announcement->public_id}/edit"], ['put', self::ADMIN."/{$announcement->public_id}"],
            ['post', self::ADMIN.'/preview'], ['post', self::ADMIN."/{$announcement->public_id}/end"],
            ['get', self::ADMIN."/{$announcement->public_id}/delete"], ['delete', self::ADMIN."/{$announcement->public_id}"],
        ] as [$method, $uri]) {
            $this->actingAs($user)->{$method}($uri, $this->form())->assertForbidden();
        }
        $this->assertSame(1, Announcement::query()->count());
    }

    public function test_only_users_allowed_by_the_gate_can_open_the_pages(): void
    {
        $admin = $this->allowAdmin();

        $this->actingAs(AnnouncementReader::withId(1))->get(self::ADMIN)->assertForbidden();
        $this->assertNoInlineCode($this->actingAs($admin)->get(self::ADMIN)->assertOk());
    }

    public function test_creating_converts_the_input_time_to_utc_and_dispatches_an_event(): void
    {
        Event::fake([AnnouncementSaved::class]);
        $admin = $this->allowAdmin();

        $this->actingAs($admin)->post(self::ADMIN, $this->form())->assertRedirect(route('foundation.announcements.admin.index'));

        $announcement = Announcement::query()->sole();
        $this->assertSame('保守のお知らせ', $announcement->title);
        $this->assertTrue($announcement->important);
        $this->assertSame(Announcement::PUBLISHED, $announcement->status);
        $this->assertSame('2026-12-20 13:00:00', $announcement->starts_at);
        $this->assertSame('2026-12-20 17:00:00', $announcement->ends_at);
        Event::assertDispatched(AnnouncementSaved::class, fn (AnnouncementSaved $event) => $event->announcement->is($announcement)
            && $event->action === 'created' && (int) $event->actor?->getAuthIdentifier() === 9);
    }

    public function test_the_create_page_suggests_an_end_thirty_days_after_the_start(): void
    {
        // 日本時間の 2026-03-15 09:30
        $response = $this->actingAs($this->allowAdmin())->get(self::ADMIN.'/create')->assertOk();

        $response->assertSee('name="starts_at" value="2026-03-15T09:30"', escape: false);
        $response->assertSee('name="ends_at" value="2026-04-14T09:30"', escape: false);
        $response->assertSee('type="datetime-local"', escape: false);
        $this->assertNoInlineCode($response);
    }

    public function test_invalid_input_is_rejected_with_japanese_messages(): void
    {
        $admin = $this->allowAdmin();
        foreach ([
            [['title' => ''], 'title', '題名を入力してください。'],
            [['title' => str_repeat('あ', 101)], 'title', '題名は100字までにしてください。'],
            [['body' => str_repeat('あ', 1001)], 'body', '本文は1,000字までにしてください。'],
            [['body' => str_repeat('https://example.com/a ', 6)], 'body', 'リンクは5つまでにしてください。'],
            [['body' => '[x](javascript:alert(1))'], 'body', '本文のリンクの URL は'],
            [['ends_at' => '2026-12-20T21:00'], 'ends_at', '終了は開始より後にしてください。'],
            [['status' => 'archived'], 'status', '下書きか公開かを選んでください。'],
            [['starts_at' => '2026/12/20'], 'starts_at', '開始の日時を入力してください。'],
        ] as [$overrides, $field, $message]) {
            $response = $this->actingAs($admin)->from(self::ADMIN.'/create')->post(self::ADMIN, $this->form($overrides));
            $response->assertRedirect(self::ADMIN.'/create');
            $errors = session('errors')?->get($field) ?? [];
            $this->assertNotSame([], array_filter($errors, fn (string $error) => str_contains($error, $message)), $field.': '.implode(' / ', $errors));
        }
        $this->assertSame(0, Announcement::query()->count());
    }

    public function test_an_input_with_seconds_is_accepted(): void
    {
        $this->actingAs($this->allowAdmin())->post(self::ADMIN, $this->form([
            'starts_at' => '2026-12-20T22:00:00',
            'ends_at' => '2026-12-21T02:00:30',
        ]))->assertRedirect(route('foundation.announcements.admin.index'));

        $announcement = Announcement::query()->sole();
        $this->assertSame('2026-12-20 13:00:00', $announcement->starts_at);
        $this->assertSame('2026-12-20 17:00:30', $announcement->ends_at);
    }

    public function test_a_time_that_does_not_exist_in_the_timezone_is_rejected_with_a_japanese_message(): void
    {
        // 夏時間の始まり：2027-03-14 の 2:00〜2:59 はニューヨークの時刻にない
        config()->set('foundation.announcements.timezone', 'America/New_York');
        $admin = $this->allowAdmin();

        foreach ([
            [['starts_at' => '2027-03-14T02:30', 'ends_at' => '2027-03-20T02:00'], 'starts_at'],
            [['starts_at' => '2027-03-10T02:00', 'ends_at' => '2027-03-14T02:30:00'], 'ends_at'],
        ] as [$overrides, $field]) {
            $this->actingAs($admin)->from(self::ADMIN.'/create')->post(self::ADMIN, $this->form($overrides))
                ->assertRedirect(self::ADMIN.'/create');
            $errors = session('errors')?->get($field) ?? [];
            $this->assertNotSame([], array_filter($errors, fn (string $error) => str_contains($error, '夏時間')), $field.': '.implode(' / ', $errors));
        }
        $this->assertSame(0, Announcement::query()->count());
    }

    public function test_a_hundred_character_title_and_a_thousand_character_body_are_accepted(): void
    {
        $this->actingAs($this->allowAdmin())->post(self::ADMIN, $this->form(['title' => str_repeat('あ', 100), 'body' => str_repeat('い', 1000)]))
            ->assertSessionHasNoErrors();

        $this->assertSame(1, Announcement::query()->count());
    }

    public function test_the_list_shows_state_period_and_read_count_newest_first(): void
    {
        $this->announcement(['title' => 'ended', 'starts_at' => '2026-02-01 00:00:00', 'ends_at' => '2026-03-01 00:00:00']);
        $live = $this->announcement(['title' => 'live', 'starts_at' => '2026-03-10 00:00:00']);
        $this->announcement(['title' => 'scheduled', 'starts_at' => '2026-03-20 00:00:00']);
        $this->announcement(['title' => 'draft', 'status' => Announcement::DRAFT, 'starts_at' => '2026-03-25 00:00:00']);
        app(Announcements::class)->markRead(AnnouncementReader::withId(1), [$live->public_id]);
        app(Announcements::class)->markRead(AnnouncementReader::withId(2), [$live->public_id]);

        $response = $this->actingAs($this->allowAdmin())->get(self::ADMIN)->assertOk();

        $response->assertSeeInOrder(['draft', '下書き', 'scheduled', '公開予定', 'live', '公開中', 'ended', '終了']);
        // 期間は設定の時間帯（日本時間）で出す
        $response->assertSee('2026-03-10 09:00');
        $response->assertSee('2人');
    }

    public function test_editing_a_live_announcement_keeps_its_read_marks(): void
    {
        Event::fake([AnnouncementSaved::class]);
        $live = $this->announcement(['starts_at' => '2026-03-10 00:00:00']);
        app(Announcements::class)->markRead(AnnouncementReader::withId(1), [$live->public_id]);
        $admin = $this->allowAdmin();

        $edit = $this->actingAs($admin)->get(self::ADMIN."/{$live->public_id}/edit")->assertOk();
        $edit->assertSee('name="starts_at" value="2026-03-10T09:00"', escape: false);
        $this->assertNoInlineCode($edit);

        $this->actingAs($admin)->put(self::ADMIN."/{$live->public_id}", $this->form([
            'title' => '題名を変えた', 'starts_at' => '2026-03-10T09:00', 'ends_at' => '2026-04-01T09:00',
        ]))->assertRedirect();

        $this->assertSame('題名を変えた', $live->fresh()->title);
        $this->assertSame(1, DB::table(AnnouncementRead::TABLE)->count());
        Event::assertDispatched(AnnouncementSaved::class, fn (AnnouncementSaved $event) => $event->action === 'updated');
    }

    public function test_turning_a_published_announcement_back_to_draft_hides_it_at_once(): void
    {
        $live = $this->announcement(['starts_at' => '2026-03-10 00:00:00']);

        $this->actingAs($this->allowAdmin())->put(self::ADMIN."/{$live->public_id}", $this->form([
            'status' => Announcement::DRAFT, 'starts_at' => '2026-03-10T09:00', 'ends_at' => '2026-04-01T09:00',
        ]))->assertRedirect();

        $this->assertSame([], app(Announcements::class)->visible()->pluck('id')->all());
    }

    public function test_ending_now_sets_the_end_to_now_only_for_live_announcements(): void
    {
        Event::fake([AnnouncementSaved::class]);
        $live = $this->announcement(['starts_at' => '2026-03-10 00:00:00']);
        $draft = $this->announcement(['status' => Announcement::DRAFT]);
        $admin = $this->allowAdmin();

        $this->actingAs($admin)->post(self::ADMIN."/{$live->public_id}/end")->assertRedirect();
        $this->actingAs($admin)->post(self::ADMIN."/{$draft->public_id}/end")->assertNotFound();

        $this->assertSame('2026-03-15 00:30:00', $live->fresh()->ends_at);
        $this->assertSame('2026-04-01 00:00:00', $draft->fresh()->ends_at);
        Event::assertDispatched(AnnouncementSaved::class, fn (AnnouncementSaved $event) => $event->action === 'ended');
    }

    public function test_deleting_goes_through_a_confirmation_and_removes_the_read_marks(): void
    {
        Event::fake([AnnouncementDeleted::class]);
        $live = $this->announcement(['title' => '消すお知らせ', 'starts_at' => '2026-03-10 00:00:00']);
        $other = $this->announcement(['starts_at' => '2026-03-10 00:00:00']);
        app(Announcements::class)->markRead(AnnouncementReader::withId(1), [$live->public_id, $other->public_id]);
        $admin = $this->allowAdmin();

        $confirm = $this->actingAs($admin)->get(self::ADMIN."/{$live->public_id}/delete")->assertOk();
        $confirm->assertSee('消すお知らせ');
        $confirm->assertSee('name="_method" value="DELETE"', escape: false);
        $this->assertNoInlineCode($confirm);

        $this->actingAs($admin)->delete(self::ADMIN."/{$live->public_id}")->assertRedirect(route('foundation.announcements.admin.index'));

        $this->assertSame([$other->public_id], Announcement::query()->pluck('public_id')->all());
        $this->assertSame([$other->public_id], DB::table(AnnouncementRead::TABLE)->pluck('announcement_key')->all());
        Event::assertDispatched(AnnouncementDeleted::class, fn (AnnouncementDeleted $event) => $event->publicId === $live->public_id
            && (int) $event->actor?->getAuthIdentifier() === 9);
    }

    public function test_the_preview_renders_the_input_without_saving_and_escapes_html(): void
    {
        $response = $this->actingAs($this->allowAdmin())->post(self::ADMIN.'/preview', $this->form([
            'title' => '<b>題名</b>',
            'body' => "<script>alert(1)</script>\n[詳しく](https://example.com/x)",
        ]))->assertOk();

        $this->assertSame(0, Announcement::query()->count());
        $response->assertSee('&lt;b&gt;題名&lt;/b&gt;', escape: false);
        $response->assertDontSee('<b>題名</b>', escape: false);
        $response->assertDontSee('<script>alert(1)', escape: false);
        $response->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;<br><a', escape: false);
        $response->assertSee('<a href="https://example.com/x" target="_blank" rel="noopener noreferrer">詳しく</a>', escape: false);
        $response->assertSee('（別のタブで開きます）');
        // 入力した内容を、続けて保存できるフォームに戻す
        $response->assertSee('name="title" value="&lt;b&gt;題名&lt;/b&gt;"', escape: false);
        $this->assertNoInlineCode($response, components: true);
    }

    public function test_the_preview_draws_with_the_components_from_json_data(): void
    {
        $response = $this->actingAs($this->allowAdmin())->post(self::ADMIN.'/preview', $this->form([
            'title' => '題名</script><script>alert(1)</script>',
            'body' => "<script>alert(1)</script>\n[詳しく](https://example.com/x)",
        ]))->assertOk();
        $html = (string) $response->getContent();

        // 部品のスクリプトのタグはプレビューのときだけ
        $response->assertSee(app(Announcements::class)->scripts()->toHtml(), escape: false);
        $this->assertSame(1, substr_count($html, 'data-foundation-announcements'));
        $response->assertSee('<foundation-announcement-banner preview>', escape: false);
        $response->assertSee('<foundation-announcement-bell preview>', escape: false);

        // JSON の中の </script> は \u003C/script\u003E になり、データの要素を閉じない
        $this->assertSame(2, preg_match_all('/<script type="application\/json">(.*?)<\/script>/s', $html, $matches));
        $this->assertStringNotContainsString('<', $matches[1][0]);
        $this->assertStringContainsString('\u003C/script\u003E', $matches[1][0]);
        $data = json_decode($matches[1][0], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('題名</script><script>alert(1)</script>', $data['items'][0]['title']);
        $this->assertTrue($data['items'][0]['important']);
        $this->assertSame('2026年12月20日', $data['items'][0]['date']);
        $this->assertSame([
            ['t' => 'text', 'v' => '<script>alert(1)</script>'],
            ['t' => 'br'],
            ['t' => 'link', 'v' => '詳しく', 'href' => 'https://example.com/x', 'external' => true],
        ], $data['items'][0]['body']);
        $this->assertSame('重要', $data['labels']['important']);
        $this->assertSame($matches[1][0], $matches[1][1]);
    }

    public function test_the_preview_of_a_normal_announcement_has_no_banner(): void
    {
        $response = $this->actingAs($this->allowAdmin())->post(self::ADMIN.'/preview', $this->form(['important' => '0']))->assertOk();

        $response->assertDontSee('<foundation-announcement-banner', escape: false);
        $response->assertSee('<foundation-announcement-bell preview>', escape: false);
    }

    public function test_pages_other_than_the_preview_load_no_script(): void
    {
        $admin = $this->allowAdmin();

        foreach ([self::ADMIN, self::ADMIN.'/create'] as $page) {
            $this->assertNoInlineCode($this->actingAs($admin)->get($page)->assertOk());
        }
    }

    public function test_the_preview_also_works_from_the_edit_form(): void
    {
        $live = $this->announcement();

        $this->actingAs($this->allowAdmin())->put(self::ADMIN.'/preview', $this->form())->assertOk();

        $this->assertSame('保守のお知らせ', $live->fresh()->title);
    }

    public function test_the_views_can_be_published(): void
    {
        $paths = \Illuminate\Support\ServiceProvider::pathsToPublish(\Miraqceed\Foundation\FoundationServiceProvider::class, 'foundation-announcement-views');

        $this->assertCount(1, $paths);
        $this->assertDirectoryExists((string) array_key_first($paths));
        $this->assertStringEndsWith('views/vendor/foundation/announcements', (string) array_values($paths)[0]);
    }
}
