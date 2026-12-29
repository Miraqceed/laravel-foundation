<?php

namespace Miraqceed\Foundation\Tests\Support;

use Miraqceed\Foundation\Announcements\Announcement;

/** お知らせの試しの行を作る。時刻は UTC の文字 */
trait CreatesAnnouncements
{
    /** @param  array<string, mixed>  $attributes */
    protected function announcement(array $attributes = []): Announcement
    {
        return Announcement::create([
            'title' => '保守のお知らせ',
            'body' => '',
            'important' => false,
            'status' => Announcement::PUBLISHED,
            'starts_at' => '2026-03-01 00:00:00',
            'ends_at' => '2026-04-01 00:00:00',
            ...$attributes,
        ]);
    }
}
