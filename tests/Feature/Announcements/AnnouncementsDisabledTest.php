<?php

namespace Miraqceed\Foundation\Tests\Feature\Announcements;

use Illuminate\Support\Facades\Route;
use Miraqceed\Foundation\Tests\TestCase;

/** 導入しただけでは変わらない：表のマイグレーションも経路も登録しない */
class AnnouncementsDisabledTest extends TestCase
{
    public function test_migrations_are_not_loaded_when_disabled(): void
    {
        // 表の有無は、ほかの試しが作った DB の残りで変わる。マイグレーションの配置場所が登録されないことで確認する
        $paths = array_filter(app('migrator')->paths(), fn ($path) => str_contains($path, 'announcement-migrations'));

        $this->assertSame([], array_values($paths));
    }

    public function test_routes_are_not_registered_when_disabled(): void
    {
        $names = array_filter(
            array_keys(Route::getRoutes()->getRoutesByName()),
            fn (string $name) => str_starts_with($name, 'foundation.announcements.'),
        );

        $this->assertSame([], array_values($names));
    }
}
