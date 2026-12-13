<?php

namespace Miraqceed\Foundation\Tests\Feature\Announcements;

use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Miraqceed\Foundation\Announcements\AnnouncementRead;
use Miraqceed\Foundation\Announcements\Announcements;
use Miraqceed\Foundation\Tests\Support\AnnouncementReader;
use Miraqceed\Foundation\Tests\Support\CreatesAnnouncements;
use Miraqceed\Foundation\Tests\Support\RefreshesAnnouncementDatabase;
use Miraqceed\Foundation\Tests\TestCase;

/**
 * 並びを決めた同時の書き込み（2つのタブ）：既読の行を読んだ直後に、同じ人・同じお知らせの行を割り込ませて書く。
 * 一意の索引の違反で例外にせず、更新でやり直す。SQLite でも実行する
 */
class ReadMarkRaceTest extends TestCase
{
    use CreatesAnnouncements;
    use RefreshesAnnouncementDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('foundation.announcements.enabled', true);
    }

    /** 既読の表を読んだ直後に一度だけ $interleave を呼ぶ */
    private function afterReadingMarks(\Closure $interleave): \Closure
    {
        $armed = true;
        DB::listen(function (QueryExecuted $query) use (&$armed, $interleave): void {
            if (! $armed || ! str_contains($query->sql, AnnouncementRead::TABLE) || ! str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
                return;
            }
            $armed = false;
            $interleave();
        });

        return function () use (&$armed): bool {
            return $armed;
        };
    }

    public function test_a_read_mark_written_by_another_request_meanwhile_does_not_fail(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-03-15 00:00:00', 'UTC'));
        $announcement = $this->announcement();
        $announcements = $this->app->make(Announcements::class);
        $reader = AnnouncementReader::withId(1);
        $stillArmed = $this->afterReadingMarks(fn () => $announcements->markRead($reader, [$announcement->public_id]));

        $this->assertSame(1, $announcements->markRead($reader, [$announcement->public_id]));

        $this->assertFalse($stillArmed(), '割り込ませられなかった');
        $this->assertSame(1, DB::table(AnnouncementRead::TABLE)->count());
        $this->assertNotNull(DB::table(AnnouncementRead::TABLE)->value('read_at'));
    }

    public function test_a_dismissal_racing_a_read_mark_keeps_both(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-03-15 00:00:00', 'UTC'));
        $announcement = $this->announcement(['important' => true]);
        $announcements = $this->app->make(Announcements::class);
        $reader = AnnouncementReader::withId(1);
        $stillArmed = $this->afterReadingMarks(fn () => $announcements->markRead($reader, [$announcement->public_id]));

        $this->assertTrue($announcements->dismiss($reader, $announcement->public_id));

        $this->assertFalse($stillArmed(), '割り込ませられなかった');
        $row = DB::table(AnnouncementRead::TABLE)->sole();
        $this->assertNotNull($row->read_at);
        $this->assertNotNull($row->dismissed_at);
    }
}
