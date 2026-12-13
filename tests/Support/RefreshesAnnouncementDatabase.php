<?php

namespace Miraqceed\Foundation\Tests\Support;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Schema;

/**
 * お知らせの表を使う試しの RefreshDatabase。
 * ほかのクラスがお知らせの表なしで作った後でも、表がなければ作り直す（RefreshesNoticeDatabase と同じ形）
 */
trait RefreshesAnnouncementDatabase
{
    use RefreshDatabase {
        refreshTestDatabase as refreshWithoutAnnouncementTables;
    }

    protected function refreshTestDatabase(): void
    {
        if (! Schema::hasTable('foundation_announcements')
            || ! Schema::hasTable('foundation_announcement_reads')
            || (config('foundation.monitoring.enabled') && ! Schema::hasTable('foundation_alerts'))) {
            RefreshDatabaseState::$migrated = false;
        }

        $this->refreshWithoutAnnouncementTables();
    }

    /** クラスが終わったら移行の状態を戻す（次のクラスが、自分の要る表のない DB をそのまま使わないように） */
    public static function tearDownAfterClass(): void
    {
        RefreshDatabaseState::$migrated = false;

        parent::tearDownAfterClass();
    }
}
