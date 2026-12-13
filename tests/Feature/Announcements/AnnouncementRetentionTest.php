<?php

namespace Miraqceed\Foundation\Tests\Feature\Announcements;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Miraqceed\Foundation\Announcements\Announcement;
use Miraqceed\Foundation\Announcements\AnnouncementRead;
use Miraqceed\Foundation\Tests\Support\RefreshesAnnouncementDatabase;
use Miraqceed\Foundation\Tests\TestCase;

/** 消す決まり：終了から keep_days 日を過ぎたお知らせと、その既読の行。お知らせのない既読の行 */
class AnnouncementRetentionTest extends TestCase
{
    use RefreshesAnnouncementDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('foundation.announcements.enabled', true);
    }

    public function test_announcements_ended_more_than_keep_days_ago_are_pruned_with_their_reads(): void
    {
        $this->travelTo('2027-03-20 12:00:00');
        // 終了から365日と1秒・364日
        $this->announcement(self::id('OLD'), ends: '2026-03-20 11:59:59');
        $this->announcement(self::id('RECENT'), ends: '2026-03-21 12:00:00');
        $this->read(self::id('OLD'), '1');
        $this->read(self::id('RECENT'), '1');

        Artisan::call('model:prune', ['--model' => [Announcement::class]]);

        $this->assertSame([self::id('RECENT')], DB::table(Announcement::TABLE)->pluck('public_id')->all());
        $this->assertSame([self::id('RECENT')], DB::table(AnnouncementRead::TABLE)->pluck('announcement_key')->all());
    }

    public function test_announcements_are_not_pruned_when_keep_days_is_null(): void
    {
        config(['foundation.announcements.keep_days' => null]);
        $this->travelTo('2030-01-01 00:00:00');
        $this->announcement(self::id('OLD'), ends: '2026-03-20 00:00:00');

        Artisan::call('model:prune', ['--model' => [Announcement::class]]);

        $this->assertSame([self::id('OLD')], DB::table(Announcement::TABLE)->pluck('public_id')->all());
    }

    public function test_reads_without_an_announcement_are_pruned(): void
    {
        $this->announcement(self::id('LIVE'), ends: '2026-04-01 00:00:00');
        $this->read(self::id('LIVE'), '1');
        $this->read(self::id('GONE'), '1');

        Artisan::call('model:prune', ['--model' => [AnnouncementRead::class]]);

        $this->assertSame([self::id('LIVE')], DB::table(AnnouncementRead::TABLE)->pluck('announcement_key')->all());
    }

    /** 26字の public_id（char(26) は PostgreSQL で後ろを空白で埋める） */
    private static function id(string $name): string
    {
        return str_pad($name, 26, '0');
    }

    private function announcement(string $publicId, string $ends): void
    {
        DB::table(Announcement::TABLE)->insert([
            'public_id' => $publicId, 'title' => 't', 'body' => '', 'important' => false, 'audience' => 'all',
            'status' => 'published', 'starts_at' => '2026-01-01 00:00:00', 'ends_at' => $ends,
            'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00',
        ]);
    }

    private function read(string $key, string $readerId): void
    {
        DB::table(AnnouncementRead::TABLE)->insert([
            'announcement_key' => $key, 'reader_type' => 'user', 'reader_id' => $readerId, 'read_at' => '2026-02-01 00:00:00',
            'created_at' => '2026-02-01 00:00:00', 'updated_at' => '2026-02-01 00:00:00',
        ]);
    }
}
