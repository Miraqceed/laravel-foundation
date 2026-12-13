<?php

namespace Miraqceed\Foundation\Announcements\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 利用者の API の先頭の中間処理：答えを JSON にし（ログインしていなければ転送でなく 401 の JSON。CSRF の失敗も 419 の JSON）、
 * どの答えにも Cache-Control: no-store を付ける（人ごとの中身）
 */
final class JsonOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->headers->set('Accept', 'application/json');

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
