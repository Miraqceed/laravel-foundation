<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 運営から利用者へのお知らせ（Announcements）と、人ごとの既読・閉じた印。
 * 時刻は dateTime に UTC で書く（timestamp は MySQL で接続の時間帯の変換が入り、timestampTz は MySQL にない）。
 * 既読の表はお知らせを外部キーでなく public_id の文字で指し、利用者は種類と id の文字で持つ（鍵の型を問わない）
 */
return new class extends Migration
{
    public function up(): void
    {
        // MySQL・MariaDB の既定の照合順序は、大文字・小文字を区別せずに比べる。鍵の列は字のとおりに比べる照合順序にする
        $exact = match (Schema::getConnection()->getDriverName()) {
            'mysql' => 'utf8mb4_0900_bin',
            'mariadb' => 'utf8mb4_nopad_bin',
            default => null,
        };

        Schema::create('foundation_announcements', function (Blueprint $table) use ($exact) {
            $table->id();
            $publicId = $table->char('public_id', 26)->unique();
            if ($exact !== null) {
                $publicId->charset('utf8mb4')->collation($exact);
            }
            $table->string('title', 100);
            $table->text('body');
            $table->boolean('important')->default(false);
            $table->string('audience', 32)->default('all');
            $table->string('status', 16);
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            $table->index(['status', 'starts_at']);
            $table->index('ends_at');
        });

        Schema::create('foundation_announcement_reads', function (Blueprint $table) use ($exact) {
            $table->id();
            $key = $table->string('announcement_key', 64);
            $type = $table->string('reader_type', 255);
            $id = $table->string('reader_id', 64);
            if ($exact !== null) {
                foreach ([$key, $type, $id] as $column) {
                    $column->charset('utf8mb4')->collation($exact);
                }
            }
            $table->dateTime('read_at')->nullable();
            $table->dateTime('dismissed_at')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            // 既定の索引の名前は MySQL の上限（64字）を超えるので、短い名前を付ける
            $table->unique(['announcement_key', 'reader_type', 'reader_id'], 'foundation_announcement_reads_key_reader_unique');
            $table->index(['reader_type', 'reader_id'], 'foundation_announcement_reads_reader_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('foundation_announcement_reads');
        Schema::dropIfExists('foundation_announcements');
    }
};
