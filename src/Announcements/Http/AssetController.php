<?php

namespace Miraqceed\Foundation\Announcements\Http;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Miraqceed\Foundation\Announcements\Announcements;

/**
 * パッケージのファイル（部品の JS・CSS と運営の画面の CSS）を返す。決めたファイルだけ。中間処理を付けない（セッション・クッキーを作らない）。
 * URL の id が今の中身のハッシュと同じなら1年覚えさせ（版を上げると URL が変わる）、違えば毎回確認させる
 */
final class AssetController
{
    public function __invoke(Request $request, Announcements $announcements, string $file): Response
    {
        abort_unless(isset(Announcements::ASSETS[$file]), 404);

        $current = $request->query('id') === $announcements->assetHash($file);

        return new Response($announcements->assetContents($file), 200, [
            'Content-Type' => Announcements::ASSETS[$file],
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => $current ? 'public, max-age=31536000, immutable' : 'no-cache',
        ]);
    }
}
