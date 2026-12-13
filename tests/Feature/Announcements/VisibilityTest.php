<?php

namespace Miraqceed\Foundation\Tests\Feature\Announcements;

use Carbon\CarbonImmutable;
use Miraqceed\Foundation\Announcements\Announcement;
use Miraqceed\Foundation\Announcements\Announcements;
use Miraqceed\Foundation\Tests\Support\AnnouncementReader;
use Miraqceed\Foundation\Tests\Support\CreatesAnnouncements;
use Miraqceed\Foundation\Tests\Support\RefreshesAnnouncementDatabase;
use Miraqceed\Foundation\Tests\TestCase;

/** 見せる判定（1か所）と、利用者への答えの形 */
class VisibilityTest extends TestCase
{
    use CreatesAnnouncements;
    use RefreshesAnnouncementDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('foundation.announcements.enabled', true);
        $app['config']->set('app.url', 'https://app.example');
        $app['config']->set('app.locale', 'ja');
    }

    private function visibleIds(?string $now = null): array
    {
        $at = $now === null ? null : CarbonImmutable::parse($now, 'UTC');

        return app(Announcements::class)->visible($at)->pluck('title')->all();
    }

    public function test_only_published_started_unended_announcements_for_everyone_are_visible(): void
    {
        $this->announcement(['title' => 'live']);
        $this->announcement(['title' => 'draft', 'status' => Announcement::DRAFT]);
        $this->announcement(['title' => 'scheduled', 'starts_at' => '2026-03-20 00:00:00']);
        $this->announcement(['title' => 'ended', 'ends_at' => '2026-03-10 00:00:00']);
        $this->announcement(['title' => 'other audience', 'audience' => 'plan:pro']);

        $this->assertSame(['live'], $this->visibleIds('2026-03-15 00:00:00'));
    }

    public function test_the_start_is_inclusive_and_the_end_is_exclusive(): void
    {
        $this->announcement(['title' => 'a', 'starts_at' => '2026-03-01 12:00:00', 'ends_at' => '2026-03-02 12:00:00']);

        $this->assertSame([], $this->visibleIds('2026-03-01 11:59:59'));
        $this->assertSame(['a'], $this->visibleIds('2026-03-01 12:00:00'));
        $this->assertSame(['a'], $this->visibleIds('2026-03-02 11:59:59'));
        $this->assertSame([], $this->visibleIds('2026-03-02 12:00:00'));
    }

    public function test_now_is_the_current_time_when_not_given_and_the_app_timezone_does_not_move_it(): void
    {
        $this->announcement(['title' => 'a', 'starts_at' => '2026-03-01 12:00:00', 'ends_at' => '2026-03-02 12:00:00']);
        $previous = date_default_timezone_get();
        config(['app.timezone' => 'Asia/Tokyo']);
        date_default_timezone_set('Asia/Tokyo');

        try {
            // 日本時間の 2026-03-01 20:59:59 は UTC の 11:59:59
            $this->travelTo(CarbonImmutable::parse('2026-03-01 20:59:59', 'Asia/Tokyo'));
            $this->assertSame([], $this->visibleIds());
            $this->travelTo(CarbonImmutable::parse('2026-03-01 21:00:00', 'Asia/Tokyo'));
            $this->assertSame(['a'], $this->visibleIds());
        } finally {
            date_default_timezone_set($previous);
        }
    }

    public function test_the_list_is_the_newest_twenty_by_start_then_by_id(): void
    {
        for ($i = 1; $i <= 21; $i++) {
            $this->announcement(['title' => "n{$i}", 'starts_at' => sprintf('2026-03-01 00:%02d:00', $i)]);
        }
        // 同じ開始なら、後から作ったものが先
        $this->announcement(['title' => 'same-later', 'starts_at' => '2026-03-01 00:21:00']);
        $this->travelTo(CarbonImmutable::parse('2026-03-15 00:00:00', 'UTC'));

        $summary = app(Announcements::class)->summaryFor(AnnouncementReader::withId(1));

        $titles = array_column($summary['items'], 'title');
        $this->assertCount(20, $titles);
        $this->assertSame(['same-later', 'n21', 'n20'], array_slice($titles, 0, 3));
        $this->assertSame('n3', $titles[19]);
    }

    public function test_the_summary_has_the_documented_shape(): void
    {
        config(['foundation.announcements.timezone' => 'Asia/Tokyo']);
        $announcement = $this->announcement([
            'title' => '12月20日の夜に停止します',
            'body' => "22時から止まります。\n[詳しく](https://example.com/maintenance)",
            'important' => true,
            // 日本時間では 2026-12-13
            'starts_at' => '2026-12-12 15:00:00',
            'ends_at' => '2026-12-21 00:00:00',
        ]);
        $this->travelTo(CarbonImmutable::parse('2026-12-13 00:00:00', 'UTC'));

        $summary = app(Announcements::class)->summaryFor(AnnouncementReader::withId(1));

        $this->assertSame(1, $summary['v']);
        $this->assertSame(1, $summary['unread']);
        $this->assertSame([[
            'id' => $announcement->public_id,
            'title' => '12月20日の夜に停止します',
            'body' => [
                ['t' => 'text', 'v' => '22時から止まります。'],
                ['t' => 'br'],
                ['t' => 'link', 'v' => '詳しく', 'href' => 'https://example.com/maintenance', 'external' => true],
            ],
            'important' => true,
            'date' => '2026年12月13日',
            'read' => false,
            'dismissed' => false,
        ]], $summary['items']);
        $this->assertSame([
            'bell' => 'お知らせ',
            'unread' => '未読 :count 件',
            'bell_unread' => 'お知らせ（未読 :count 件）',
            'empty' => 'お知らせはありません',
            'close' => '「:title」を閉じる',
            'important' => '重要',
            'more' => '詳しく',
            'new_tab' => '（別のタブで開きます）',
            'banner' => '重要なお知らせ',
        ], $summary['labels']);
    }

    public function test_the_date_uses_the_app_timezone_when_none_is_set(): void
    {
        config(['app.timezone' => 'Asia/Tokyo', 'foundation.announcements.timezone' => null]);
        $this->announcement(['starts_at' => '2026-12-12 15:00:00', 'ends_at' => '2026-12-21 00:00:00']);
        $this->travelTo(CarbonImmutable::parse('2026-12-13 00:00:00', 'UTC'));

        $summary = app(Announcements::class)->summaryFor(AnnouncementReader::withId(1));

        $this->assertSame('2026年12月13日', $summary['items'][0]['date']);
    }

    public function test_announcements_started_before_the_reader_signed_up_are_shown(): void
    {
        $this->announcement(['title' => 'old', 'starts_at' => '2026-01-01 00:00:00', 'ends_at' => '2026-12-31 00:00:00']);
        $reader = AnnouncementReader::withId(5);
        $reader->created_at = '2026-06-01 00:00:00';
        $this->travelTo(CarbonImmutable::parse('2026-07-01 00:00:00', 'UTC'));

        $this->assertSame(['old'], array_column(app(Announcements::class)->summaryFor($reader)['items'], 'title'));
    }
}
