<?php

namespace Miraqceed\Foundation\Announcements\Http;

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
        return new JsonResponse($this->announcements->summaryFor($request->user()));
    }

    public function read(Request $request): Response
    {
        $ids = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:50'],
            'ids.*' => ['required', 'string', 'max:64'],
        ])['ids'];

        abort_if($this->announcements->markRead($request->user(), array_values($ids)) === 0, 404);

        return response()->noContent();
    }

    public function dismiss(Request $request, string $id): Response
    {
        abort_unless($this->announcements->dismiss($request->user(), $id), 404);

        return response()->noContent();
    }
}
