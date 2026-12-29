<?php

namespace Miraqceed\Foundation\Tests\Feature\Announcements;

use Miraqceed\Foundation\Announcements\Announcements;
use Miraqceed\Foundation\Tests\Support\AnnouncementReader;
use Miraqceed\Foundation\Tests\Support\AnnouncementUuidReader;
use Miraqceed\Foundation\Tests\TestCase;

/** 部品の属性 viewer に渡す利用者の印：中身の読めない文字。同じ人なら同じ、違う人なら違う。ログインしていなければ空 */
class ViewerMarkTest extends TestCase
{
    private function viewer(mixed $user): string
    {
        return app(Announcements::class)->viewer($user);
    }

    public function test_no_user_is_an_empty_string(): void
    {
        $this->assertSame('', $this->viewer(null));
    }

    public function test_the_same_user_gets_the_same_mark(): void
    {
        $this->assertSame($this->viewer(AnnouncementReader::withId(7)), $this->viewer(AnnouncementReader::withId(7)));
    }

    public function test_another_user_gets_another_mark(): void
    {
        $this->assertNotSame($this->viewer(AnnouncementReader::withId(7)), $this->viewer(AnnouncementReader::withId(8)));
    }

    public function test_the_same_key_of_another_kind_of_user_gets_another_mark(): void
    {
        $this->assertNotSame($this->viewer(AnnouncementReader::withId(7)), $this->viewer(AnnouncementUuidReader::withId('7')));
    }

    public function test_the_mark_is_32_hex_characters_and_does_not_show_the_key(): void
    {
        $id = '0195f1c4-8a2b-7c3d-9e4f-5a6b7c8d9e0f';
        $mark = $this->viewer(AnnouncementUuidReader::withId($id));

        $this->assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $mark);
        $this->assertStringNotContainsString(str_replace('-', '', $id), $mark);
        $this->assertNotSame(substr(hash('sha256', AnnouncementUuidReader::class."\n".$id), 0, 32), $mark, '鍵のないハッシュにしない');
    }

    public function test_the_mark_changes_with_the_app_key(): void
    {
        $before = $this->viewer(AnnouncementReader::withId(7));
        config(['app.key' => 'base64:'.base64_encode(str_repeat('z', 32))]);

        $this->assertNotSame($before, $this->viewer(AnnouncementReader::withId(7)));
    }

    public function test_an_empty_app_key_stops_instead_of_making_a_guessable_mark(): void
    {
        config(['app.key' => '']);

        $this->expectException(\RuntimeException::class);
        $this->viewer(AnnouncementReader::withId(7));
    }

    public function test_no_user_is_an_empty_string_even_without_an_app_key(): void
    {
        config(['app.key' => '']);

        $this->assertSame('', $this->viewer(null));
    }
}
