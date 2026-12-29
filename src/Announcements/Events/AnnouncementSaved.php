<?php

namespace Miraqceed\Foundation\Announcements\Events;

use Illuminate\Contracts\Auth\Authenticatable;
use Miraqceed\Foundation\Announcements\Announcement;

/**
 * 運営の画面でお知らせを保存した・今すぐ終えたときに出す。監査の記録を持つアプリが聞く
 * （パッケージは書いた運営の人を表に持たない）
 */
final class AnnouncementSaved
{
    /** @param  'created'|'updated'|'ended'  $action */
    public function __construct(
        public readonly Announcement $announcement,
        public readonly ?Authenticatable $actor,
        public readonly string $action,
    ) {}
}
