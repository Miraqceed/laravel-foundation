<?php

namespace Miraqceed\Foundation\Announcements\Events;

use Illuminate\Contracts\Auth\Authenticatable;

/** 運営の画面でお知らせを削除したときに出す（既読の行も一緒に消えている） */
final class AnnouncementDeleted
{
    public function __construct(
        public readonly string $publicId,
        public readonly ?Authenticatable $actor,
    ) {}
}
