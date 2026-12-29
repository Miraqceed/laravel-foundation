<?php

namespace Miraqceed\Foundation\Announcements;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * 人ごとの既読と閉じた印。行は、既読にした・閉じたときにだけ作る（見ただけでは作らない）
 *
 * @property int $id
 * @property string $announcement_key お知らせの public_id
 * @property string $reader_type
 * @property string $reader_id
 * @property ?string $read_at UTC
 * @property ?string $dismissed_at UTC
 */
class AnnouncementRead extends Model
{
    use MassPrunable;

    public const TABLE = 'foundation_announcement_reads';

    public $timestamps = false;

    protected $table = self::TABLE;

    protected $guarded = [];

    /** お知らせのない行（運営が消した・期限で消えたお知らせの残り） */
    public function prunable(): Builder
    {
        return static::query()->whereNotExists(fn (QueryBuilder $query) => $query
            ->selectRaw('1')
            ->from(Announcement::TABLE)
            ->whereColumn(Announcement::TABLE.'.public_id', self::TABLE.'.announcement_key'));
    }
}
