<?php

namespace Miraqceed\Foundation\Tests\Feature\Announcements;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Miraqceed\Foundation\Announcements\Announcement;
use Miraqceed\Foundation\Announcements\AnnouncementRead;
use Miraqceed\Foundation\Announcements\Announcements;
use Miraqceed\Foundation\Tests\Support\AnnouncementReader;
use Miraqceed\Foundation\Tests\Support\AnnouncementUuidReader;
use Miraqceed\Foundation\Tests\Support\CreatesAnnouncements;
use Miraqceed\Foundation\Tests\Support\RefreshesAnnouncementDatabase;
use Miraqceed\Foundation\Tests\TestCase;

/** 人ごとの既読・閉じた印：見せているお知らせにだけ書く・人ごとに分かれる・消せる */
class ReadMarksTest extends TestCase
{
    use CreatesAnnouncements;
    use RefreshesAnnouncementDatabase;

    private Announcements $announcements;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('foundation.announcements.enabled', true);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->announcements = $this->app->make(Announcements::class);
        $this->travelTo(CarbonImmutable::parse('2026-03-15 00:00:00', 'UTC'));
    }

    private function item(AnnouncementReader|AnnouncementUuidReader $reader, Announcement $announcement): array
    {
        $items = array_column($this->announcements->summaryFor($reader)['items'], null, 'id');

        return $items[$announcement->public_id];
    }

    public function test_reading_is_per_reader(): void
    {
        $announcement = $this->announcement();
        $a = AnnouncementReader::withId(1);
        $b = AnnouncementReader::withId(2);

        $this->assertSame(1, $this->announcements->markRead($a, [$announcement->public_id]));

        $this->assertTrue($this->item($a, $announcement)['read']);
        $this->assertSame(0, $this->announcements->summaryFor($a)['unread']);
        $this->assertFalse($this->item($b, $announcement)['read']);
        $this->assertSame(1, $this->announcements->summaryFor($b)['unread']);
    }

    public function test_the_same_id_of_another_type_is_another_reader(): void
    {
        $announcement = $this->announcement();
        $this->announcements->markRead(AnnouncementReader::withId(1), [$announcement->public_id]);

        $other = AnnouncementUuidReader::withId('1');
        $this->assertFalse($this->item($other, $announcement)['read']);
    }

    public function test_a_uuid_reader_can_read(): void
    {
        $announcement = $this->announcement();
        $reader = AnnouncementUuidReader::withId('0195f1c4-8a2b-7c3d-9e4f-5a6b7c8d9e0f');

        $this->announcements->markRead($reader, [$announcement->public_id]);

        $this->assertTrue($this->item($reader, $announcement)['read']);
    }

    public function test_dismissing_also_marks_as_read(): void
    {
        $announcement = $this->announcement(['important' => true]);
        $reader = AnnouncementReader::withId(1);

        $this->assertTrue($this->announcements->dismiss($reader, $announcement->public_id));

        $item = $this->item($reader, $announcement);
        $this->assertTrue($item['read']);
        $this->assertTrue($item['dismissed']);
        $this->assertSame(0, $this->announcements->summaryFor($reader)['unread']);
    }

    public function test_important_announcements_count_as_unread_until_read_or_dismissed(): void
    {
        $this->announcement(['important' => true]);
        $this->announcement();

        $this->assertSame(2, $this->announcements->summaryFor(AnnouncementReader::withId(1))['unread']);
    }

    public function test_marks_are_written_only_for_visible_announcements(): void
    {
        $live = $this->announcement();
        $draft = $this->announcement(['status' => Announcement::DRAFT]);
        $ended = $this->announcement(['ends_at' => '2026-03-10 00:00:00']);
        $reader = AnnouncementReader::withId(1);

        $this->assertSame(1, $this->announcements->markRead($reader, [$live->public_id, $draft->public_id, $ended->public_id, '01JF3Z0000000000000000000Z']));
        $this->assertSame([$live->public_id], DB::table(AnnouncementRead::TABLE)->pluck('announcement_key')->all());

        $this->assertSame(0, $this->announcements->markRead($reader, [$draft->public_id]));
        $this->assertFalse($this->announcements->dismiss($reader, $draft->public_id));
        $this->assertFalse($this->announcements->dismiss($reader, $ended->public_id));
        $this->assertFalse($this->announcements->dismiss($reader, '01JF3Z0000000000000000000Z'));
        $this->assertSame(1, DB::table(AnnouncementRead::TABLE)->count());
    }

    public function test_reading_again_does_not_change_the_time(): void
    {
        $announcement = $this->announcement();
        $reader = AnnouncementReader::withId(1);
        $this->announcements->markRead($reader, [$announcement->public_id]);

        $this->travelTo(CarbonImmutable::parse('2026-03-16 00:00:00', 'UTC'));
        $this->assertSame(1, $this->announcements->markRead($reader, [$announcement->public_id]));
        $this->announcements->dismiss($reader, $announcement->public_id);

        $row = DB::table(AnnouncementRead::TABLE)->first();
        $this->assertSame('2026-03-15 00:00:00', $row->read_at);
        $this->assertSame('2026-03-16 00:00:00', $row->dismissed_at);
    }

    public function test_forget_reader_deletes_only_that_readers_rows(): void
    {
        $announcement = $this->announcement();
        $this->announcements->markRead(AnnouncementReader::withId(1), [$announcement->public_id]);
        $this->announcements->markRead(AnnouncementReader::withId(2), [$announcement->public_id]);
        $this->announcements->markRead(AnnouncementUuidReader::withId('1'), [$announcement->public_id]);

        $this->assertSame(1, $this->announcements->forgetReader(AnnouncementReader::withId(1)));

        $this->assertEqualsCanonicalizing(
            [[AnnouncementReader::class, '2'], [AnnouncementUuidReader::class, '1']],
            DB::table(AnnouncementRead::TABLE)->get()->map(fn ($row) => [$row->reader_type, $row->reader_id])->all(),
        );
    }
}
