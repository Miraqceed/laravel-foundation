<?php

namespace Miraqceed\Foundation\Tests\Support;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Foundation\Auth\User as Authenticatable;

/** お知らせの試しの利用者（uuid の鍵）。表は持たない（id を決めて作る） */
class AnnouncementUuidReader extends Authenticatable
{
    use HasUuids;

    protected $table = 'announcement_uuid_readers';

    protected $guarded = [];

    public static function withId(string $id): self
    {
        $user = new self;
        $user->id = $id;
        $user->exists = true;

        return $user;
    }
}
