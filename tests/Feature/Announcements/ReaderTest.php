<?php

namespace Miraqceed\Foundation\Tests\Feature\Announcements;

use Illuminate\Database\Eloquent\Relations\Relation;
use Miraqceed\Foundation\Announcements\Reader;
use Miraqceed\Foundation\Tests\Support\AnnouncementReader;
use Miraqceed\Foundation\Tests\Support\AnnouncementUuidReader;
use Miraqceed\Foundation\Tests\TestCase;

/** 利用者の決め方：種類はモデルの morph の名前、鍵は文字 */
class ReaderTest extends TestCase
{
    protected function tearDown(): void
    {
        Relation::morphMap([], merge: false);

        parent::tearDown();
    }

    public function test_an_int_key_becomes_a_string(): void
    {
        $reader = Reader::of(AnnouncementReader::withId(1));

        $this->assertSame(AnnouncementReader::class, $reader->type);
        $this->assertSame('1', $reader->id);
    }

    public function test_a_uuid_key_is_kept_as_it_is(): void
    {
        $reader = Reader::of(AnnouncementUuidReader::withId('0195f1c4-8a2b-7c3d-9e4f-5a6b7c8d9e0f'));

        $this->assertSame(AnnouncementUuidReader::class, $reader->type);
        $this->assertSame('0195f1c4-8a2b-7c3d-9e4f-5a6b7c8d9e0f', $reader->id);
    }

    public function test_the_morph_map_name_is_the_type(): void
    {
        Relation::morphMap(['reader' => AnnouncementReader::class]);

        $this->assertSame('reader', Reader::of(AnnouncementReader::withId(7))->type);
    }
}
