<?php

namespace Miraqceed\Foundation\Announcements;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * お知らせを読む人。種類（Eloquent のモデルなら morph の名前、ほかはクラス名）と、鍵を文字にしたもの。
 * 鍵の型（int・uuid・ulid）を問わず、同じ表に書ける
 */
final class Reader
{
    private function __construct(
        public readonly string $type,
        public readonly string $id,
    ) {}

    public static function of(Authenticatable $user): self
    {
        $type = $user instanceof Model ? $user->getMorphClass() : $user::class;

        return new self($type, (string) $user->getAuthIdentifier());
    }
}
