<?php

namespace Miraqceed\Foundation\Tests\Support;

use Illuminate\Foundation\Auth\User as Authenticatable;

/** お知らせの試しの利用者（int の鍵）。表は持たない（id を決めて作る） */
class AnnouncementReader extends Authenticatable
{
    protected $table = 'announcement_readers';

    protected $guarded = [];

    public static function withId(int $id): self
    {
        $user = new self;
        $user->id = $id;
        $user->exists = true;

        return $user;
    }
}
