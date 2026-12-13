<?php

namespace Miraqceed\Foundation\Tests\Feature\Announcements;

use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Miraqceed\Foundation\Announcements\Announcement;
use Miraqceed\Foundation\Announcements\AnnouncementRead;
use Miraqceed\Foundation\FoundationServiceProvider;
use Miraqceed\Foundation\Retention\MapBuilder;
use Miraqceed\Foundation\Retention\DataMap;
use Miraqceed\Foundation\Retention\ResolvedMap;
use Miraqceed\Foundation\Tests\Support\RefreshesAnnouncementDatabase;
use Miraqceed\Foundation\Tests\TestCase;

/** 有効にしたときの表：列・一意の索引・索引・字のとおりの比べ・コピー・台帳 */
class AnnouncementTablesTest extends TestCase
{
    use RefreshesAnnouncementDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('foundation.announcements.enabled', true);
    }

    public function test_the_tables_have_the_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('foundation_announcements', [
            'id', 'public_id', 'title', 'body', 'important', 'audience', 'status', 'starts_at', 'ends_at', 'created_at', 'updated_at',
        ]));
        $this->assertTrue(Schema::hasColumns('foundation_announcement_reads', [
            'id', 'announcement_key', 'reader_type', 'reader_id', 'read_at', 'dismissed_at', 'created_at', 'updated_at',
        ]));
    }

    public function test_the_indexes_exist(): void
    {
        $announcements = $this->indexes('foundation_announcements');
        $this->assertContains(['columns' => ['public_id'], 'unique' => true], $announcements);
        $this->assertContains(['columns' => ['status', 'starts_at'], 'unique' => false], $announcements);
        $this->assertContains(['columns' => ['ends_at'], 'unique' => false], $announcements);

        $reads = $this->indexes('foundation_announcement_reads');
        $this->assertContains(['columns' => ['announcement_key', 'reader_type', 'reader_id'], 'unique' => true], $reads);
        $this->assertContains(['columns' => ['reader_type', 'reader_id'], 'unique' => false], $reads);
    }

    public function test_public_id_is_unique(): void
    {
        $this->insertAnnouncement('01JF3Z0000000000000000000A');

        $this->expectException(UniqueConstraintViolationException::class);
        $this->insertAnnouncement('01JF3Z0000000000000000000A');
    }

    public function test_a_reader_has_one_row_per_announcement_and_the_keys_are_compared_exactly(): void
    {
        $this->insertRead('01JF3Z0000000000000000000A', 'App\Models\User', '1');
        // 大文字・小文字の違う種類・鍵は別の行（MySQL の既定の照合順序では同じと見なされる）
        $this->insertRead('01JF3Z0000000000000000000A', 'app\models\user', '1');
        $this->insertRead('01jf3z0000000000000000000a', 'App\Models\User', '1');
        $this->insertRead('01JF3Z0000000000000000000A', 'App\Models\User', 'abc');
        $this->insertRead('01JF3Z0000000000000000000A', 'App\Models\User', 'ABC');
        $this->assertSame(5, DB::table('foundation_announcement_reads')->count());

        $this->expectException(UniqueConstraintViolationException::class);
        $this->insertRead('01JF3Z0000000000000000000A', 'App\Models\User', '1');
    }

    public function test_the_migrations_can_be_published(): void
    {
        $paths = ServiceProvider::pathsToPublish(FoundationServiceProvider::class, 'foundation-announcement-migrations');

        $this->assertCount(1, $paths);
        $this->assertStringEndsWith('announcement-migrations', (string) array_key_first($paths));
        $this->assertDirectoryExists((string) array_key_first($paths));
    }

    public function test_the_data_map_counts_both_tables_when_enabled(): void
    {
        $map = ResolvedMap::from(self::map());

        $tables = $map->tables();
        $this->assertSame([Announcement::class], $tables['foundation_announcements']->models());
        $reads = $tables['foundation_announcement_reads'];
        $this->assertSame([AnnouncementRead::class], $reads->models());
        $this->assertSame(['user', 'member'], array_column($reads->erasures(), 'owner'));
        $this->assertSame(['reader', 'reader'], array_column($reads->erasures(), 'morph'));
    }

    public function test_announcements_are_kept_when_keep_days_is_null(): void
    {
        config(['foundation.announcements.keep_days' => null]);

        $rule = ResolvedMap::from(self::map())->tables()['foundation_announcements'];

        $this->assertTrue($rule->isKept());
        $this->assertSame([], $rule->models());
    }

    public function test_creating_an_announcement_sets_a_ulid_and_utc_times(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-03-01 09:00:00', 'Asia/Tokyo'));

        $announcement = Announcement::create([
            'title' => 't', 'body' => '', 'important' => false, 'status' => Announcement::DRAFT,
            'starts_at' => '2026-03-01 00:00:00', 'ends_at' => '2026-03-31 00:00:00',
        ]);

        $this->assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{26}$/', $announcement->public_id);
        $this->assertSame(Announcement::AUDIENCE_ALL, $announcement->fresh()->audience);
        $this->assertSame('2026-03-01 00:00:00', $announcement->created_at);
        $this->assertSame('2026-03-01 00:00:00', $announcement->updated_at);
    }

    private static function map(): DataMap
    {
        return new class implements DataMap
        {
            public function define(MapBuilder $map): void
            {
                $map->owner('user', table: 'users');
                $map->owner('member', table: 'members');
                $map->table('users')->erasedWith('user', column: 'id');
                $map->table('members')->erasedWith('member', column: 'id');
            }
        };
    }

    /** @return list<array{columns: list<string>, unique: bool}> */
    private function indexes(string $table): array
    {
        return array_map(
            fn (array $index) => ['columns' => $index['columns'], 'unique' => (bool) $index['unique']],
            array_values(array_filter(Schema::getIndexes($table), fn (array $index) => ! $index['primary'])),
        );
    }

    private function insertAnnouncement(string $publicId): void
    {
        DB::table('foundation_announcements')->insert([
            'public_id' => $publicId, 'title' => 't', 'body' => '', 'important' => false, 'audience' => 'all',
            'status' => 'draft', 'starts_at' => '2026-03-01 00:00:00', 'ends_at' => '2026-03-31 00:00:00',
            'created_at' => '2026-03-01 00:00:00', 'updated_at' => '2026-03-01 00:00:00',
        ]);
    }

    private function insertRead(string $key, string $type, string $id): void
    {
        DB::table('foundation_announcement_reads')->insert([
            'announcement_key' => $key, 'reader_type' => $type, 'reader_id' => $id, 'read_at' => '2026-03-01 00:00:00',
            'created_at' => '2026-03-01 00:00:00', 'updated_at' => '2026-03-01 00:00:00',
        ]);
    }
}
