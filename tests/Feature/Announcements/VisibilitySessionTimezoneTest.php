<?php

namespace Miraqceed\Foundation\Tests\Feature\Announcements;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Miraqceed\Foundation\Announcements\Announcements;
use Miraqceed\Foundation\Tests\Support\CreatesAnnouncements;
use Miraqceed\Foundation\Tests\TestCase;

/**
 * DB の接続の時間帯が、書いたときと読むときで違っても、開始・終了の境は動かない（列が時差なしの dateTime のため）。
 * つなぎ直すとトランザクションが消えるので、RefreshDatabase を使わず、表を作って消す。PostgreSQL・MySQL で実行する
 */
class VisibilitySessionTimezoneTest extends TestCase
{
    use CreatesAnnouncements;

    private string $connection;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('foundation.announcements.enabled', true);
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array(DB::getDriverName(), ['pgsql', 'mysql'], true)) {
            $this->markTestSkipped('PostgreSQL・MySQL で実行する');
        }
        $this->connection = (string) config('database.default');

        $this->migration()->down();
        $this->migration()->up();
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connectWithTimezone(null);
            $this->migration()->down();
        }

        parent::tearDown();
    }

    /** 表を作って消したので、次のクラスが今の DB をそのまま使わないように移行の状態を戻す */
    public static function tearDownAfterClass(): void
    {
        RefreshDatabaseState::$migrated = false;

        parent::tearDownAfterClass();
    }

    private function migration(): object
    {
        return require __DIR__.'/../../../database/announcement-migrations/2026_12_13_000000_create_foundation_announcement_tables.php';
    }

    private function connectWithTimezone(?string $timezone): void
    {
        config(["database.connections.{$this->connection}.timezone" => $timezone]);
        DB::purge($this->connection);
    }

    public function test_the_boundaries_do_not_move_when_the_database_session_timezone_differs(): void
    {
        $mysql = DB::getDriverName() === 'mysql';
        $this->connectWithTimezone($mysql ? '+00:00' : 'UTC');
        $this->travelTo(CarbonImmutable::parse('2026-03-01 00:00:00', 'UTC'));
        $this->announcement(['title' => 'a', 'starts_at' => '2026-03-01 12:00:00', 'ends_at' => '2026-03-02 12:00:00']);

        $this->connectWithTimezone($mysql ? '+09:00' : 'Asia/Tokyo');
        $announcements = $this->app->make(Announcements::class);
        $titles = fn (string $at) => $announcements->visible(CarbonImmutable::parse($at, 'UTC'))->pluck('title')->all();

        $this->assertSame([], $titles('2026-03-01 11:59:59'));
        $this->assertSame(['a'], $titles('2026-03-01 12:00:00'));
        $this->assertSame(['a'], $titles('2026-03-02 11:59:59'));
        $this->assertSame([], $titles('2026-03-02 12:00:00'));
    }
}
