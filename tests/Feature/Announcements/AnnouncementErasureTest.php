<?php

namespace Miraqceed\Foundation\Tests\Feature\Announcements;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Miraqceed\Foundation\Announcements\Announcement;
use Miraqceed\Foundation\Announcements\AnnouncementRead;
use Miraqceed\Foundation\Retention\Erasure;
use Miraqceed\Foundation\Retention\ResolvedMap;
use Miraqceed\Foundation\Retention\ScheduledPruning;
use Miraqceed\Foundation\Tests\Support\EmailChangeUser;
use Miraqceed\Foundation\Tests\Support\Retention\CreatesRetentionTables;
use Miraqceed\Foundation\Tests\Support\Retention\RetentionAdmin;
use Miraqceed\Foundation\Tests\Support\Retention\ShopDataMap;
use Miraqceed\Foundation\Tests\TestCase;

/** 台帳から：持ち主を消すとその人の既読の行だけが消える・2つのモデルの model:prune が schedule に要る */
class AnnouncementErasureTest extends TestCase
{
    use CreatesRetentionTables;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('foundation.retention.map', ShopDataMap::class);
        $app['config']->set('foundation.announcements.enabled', true);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->createRetentionTables();
        $this->migration()->down();
        $this->migration()->up();
    }

    protected function tearDown(): void
    {
        $this->migration()->down();
        $this->dropRetentionTables();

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

    private function read(string $type, string $id): void
    {
        DB::table(AnnouncementRead::TABLE)->insert([
            'announcement_key' => '01JF3Z0000000000000000000A', 'reader_type' => $type, 'reader_id' => $id,
            'read_at' => '2026-03-01 00:00:00', 'created_at' => '2026-03-01 00:00:00', 'updated_at' => '2026-03-01 00:00:00',
        ]);
    }

    public function test_erasing_an_owner_deletes_only_their_read_marks(): void
    {
        $alice = (int) DB::table('users')->insertGetId(['name' => 'alice', 'email' => 'alice@example.test', 'password' => 'x', 'deleted_at' => '2026-02-01 00:00:00']);
        $bob = (int) DB::table('users')->insertGetId(['name' => 'bob', 'email' => 'bob@example.test', 'password' => 'x']);
        $this->read(EmailChangeUser::class, (string) $alice);
        $this->read(EmailChangeUser::class, (string) $bob);
        // 別の表の持ち主（運営）は、同じ id でも消さない
        $this->read(RetentionAdmin::class, (string) $alice);

        $this->assertTrue($this->app->make(Erasure::class)->erase('user', $alice, when: fn () => true));

        $this->assertEqualsCanonicalizing(
            [[EmailChangeUser::class, (string) $bob], [RetentionAdmin::class, (string) $alice]],
            DB::table(AnnouncementRead::TABLE)->get()->map(fn ($row) => [$row->reader_type, $row->reader_id])->all(),
        );
    }

    public function test_both_models_need_model_prune_in_the_schedule(): void
    {
        $map = ResolvedMap::from(new ShopDataMap);

        $missing = implode("\n", ScheduledPruning::missing($map, lookAtDatabase: true, currentEnvironmentOnly: false));
        $this->assertStringContainsString(Announcement::class.'（foundation_announcements）', $missing);
        $this->assertStringContainsString(AnnouncementRead::class.'（foundation_announcement_reads）', $missing);

        $this->app->make(Schedule::class)->command('model:prune', ['--model' => [Announcement::class, AnnouncementRead::class]])->daily();

        $missing = implode("\n", ScheduledPruning::missing($map, lookAtDatabase: true, currentEnvironmentOnly: false));
        $this->assertStringNotContainsString(Announcement::class, $missing);
    }
}
