<?php

namespace Miraqceed\Foundation\Announcements\Http;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Miraqceed\Foundation\Announcements\Announcements;

/** 利用者の API：一覧・既読・閉じる。見せていない id は、下書きかどうかによらず同じ 404 */
final class ReaderController
{
    public function __construct(private readonly Announcements $announcements) {}

    public function index(Request $request): JsonResponse
    {
        return new JsonResponse($this->announcements->summaryFor($this->reader($request)));
    }

    public function read(Request $request): Response
    {
        $reader = $this->reader($request);
        $ids = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:50'],
            'ids.*' => ['required', 'string', 'max:64'],
        ])['ids'];

        abort_if($this->announcements->markRead($reader, array_values($ids)) === 0, 404);

        return response()->noContent();
    }

    public function dismiss(Request $request, string $id): Response
    {
        abort_unless($this->announcements->dismiss($this->reader($request), $id), 404);

        return response()->noContent();
    }

    /** 中間処理から auth を除いた設定でも、ログインしていない要求は 401（JSON）にする */
    private function reader(Request $request): Authenticatable
    {
        return $request->user() ?? throw new AuthenticationException;
    }
}
