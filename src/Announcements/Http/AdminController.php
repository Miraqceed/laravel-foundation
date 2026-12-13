<?php

namespace Miraqceed\Foundation\Announcements\Http;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Miraqceed\Foundation\Announcements\Announcement;
use Miraqceed\Foundation\Announcements\AnnouncementRead;
use Miraqceed\Foundation\Announcements\Announcements;
use Miraqceed\Foundation\Announcements\Body;
use Miraqceed\Foundation\Announcements\Events\AnnouncementDeleted;
use Miraqceed\Foundation\Announcements\Events\AnnouncementSaved;

/**
 * 運営が書く画面（Blade。JavaScript を使わない）。守りは経路の中間処理（アプリの入口の守り + can:foundation.announcements.manage）
 */
final class AdminController
{
    public function __construct(private readonly Announcements $announcements) {}

    public function index(): View
    {
        $list = Announcement::query()->orderByDesc('starts_at')->orderByDesc('id')->get();
        $reads = AnnouncementRead::query()
            ->whereIn('announcement_key', $list->pluck('public_id')->all())
            ->whereNotNull('read_at')
            ->groupBy('announcement_key')
            ->select('announcement_key', DB::raw('count(*) as readers'))
            ->pluck('readers', 'announcement_key');
        $now = CarbonImmutable::now();

        return view('foundation::announcements.admin.index', [
            'rows' => $list->map(fn (Announcement $announcement) => [
                'announcement' => $announcement,
                'state' => $announcement->stateAt($now),
                'readers' => (int) ($reads[$announcement->public_id] ?? 0),
            ]),
            'local' => fn (string $utc) => CarbonImmutable::parse($utc, 'UTC')->setTimezone(AnnouncementRequest::timezone())->format('Y-m-d H:i'),
        ]);
    }

    public function create(): View
    {
        $start = CarbonImmutable::now()->setTimezone(AnnouncementRequest::timezone())->startOfMinute();

        return $this->form(null, [
            'title' => '',
            'body' => '',
            'important' => false,
            'starts_at' => $start->format('Y-m-d\TH:i'),
            'ends_at' => $start->addDays(30)->format('Y-m-d\TH:i'),
        ]);
    }

    public function store(AnnouncementRequest $request): RedirectResponse
    {
        $announcement = Announcement::create($request->attributesForSave());
        event(new AnnouncementSaved($announcement, $request->user(), 'created'));

        return redirect()->route('foundation.announcements.admin.index')->with('status', trans('foundation::announcements.admin.saved'));
    }

    public function edit(string $announcement): View
    {
        $model = $this->find($announcement);

        return $this->form($model, [
            'title' => $model->title,
            'body' => $model->body,
            'important' => (bool) $model->important,
            'starts_at' => AnnouncementRequest::toInput($model->starts_at),
            'ends_at' => AnnouncementRequest::toInput($model->ends_at),
        ]);
    }

    public function update(AnnouncementRequest $request, string $announcement): RedirectResponse
    {
        $model = $this->find($announcement);
        // 公開中に編集しても、既読・閉じた印は残す
        $model->fill($request->attributesForSave());
        $model->updated_at = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');
        $model->save();
        event(new AnnouncementSaved($model, $request->user(), 'updated'));

        return redirect()->route('foundation.announcements.admin.index')->with('status', trans('foundation::announcements.admin.saved'));
    }

    /** 入力中の内容を、保存せずに利用者の画面の形で見せる（下にフォームを続けて出す） */
    public function preview(Request $request): View
    {
        $editing = $request->string('editing')->toString();
        $model = $editing === '' ? null : $this->find($editing);
        $values = [
            'title' => $request->string('title')->toString(),
            'body' => $request->string('body')->toString(),
            'important' => $request->boolean('important'),
            'starts_at' => $request->string('starts_at')->toString(),
            'ends_at' => $request->string('ends_at')->toString(),
        ];

        $body = Body::parse($values['body'], (string) config('app.url'));

        return $this->form($model, $values, preview: [
            'title' => $values['title'],
            'important' => $values['important'],
            'body' => $body,
            'problems' => array_map(fn (string $key) => (string) trans($key), Body::problems($values['body'])),
            // 画面の部品が描くデータ（利用者の API の1件と同じ形）。<script type="application/json"> に置くので、< > & ' " を \u で書く
            'json' => json_encode([
                'items' => [[
                    'id' => 'preview',
                    'title' => $values['title'],
                    'body' => $body,
                    'important' => $values['important'],
                    'date' => self::previewDate($values['starts_at']),
                    'read' => false,
                    'dismissed' => false,
                ]],
                'labels' => (array) trans('foundation::announcements.labels'),
            ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ]);
    }

    /** プレビューの日付：入力した開始の日を、利用者に出す形で（読めなければ空） */
    private static function previewDate(string $startsAt): string
    {
        try {
            return CarbonImmutable::parse($startsAt, AnnouncementRequest::timezone())->format((string) trans('foundation::announcements.date_format'));
        } catch (\Throwable) {
            return '';
        }
    }

    public function end(Request $request, string $announcement): RedirectResponse
    {
        $model = $this->find($announcement);
        abort_unless($model->stateAt(CarbonImmutable::now()) === 'live', 404);

        $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');
        $model->ends_at = $now;
        $model->updated_at = $now;
        $model->save();
        event(new AnnouncementSaved($model, $request->user(), 'ended'));

        return redirect()->route('foundation.announcements.admin.index')->with('status', trans('foundation::announcements.admin.ended'));
    }

    public function delete(string $announcement): View
    {
        return view('foundation::announcements.admin.delete', ['announcement' => $this->find($announcement)]);
    }

    public function destroy(Request $request, string $announcement): RedirectResponse
    {
        $model = $this->find($announcement);
        DB::transaction(function () use ($model): void {
            AnnouncementRead::query()->where('announcement_key', $model->public_id)->delete();
            $model->delete();
        });
        event(new AnnouncementDeleted($model->public_id, $request->user()));

        return redirect()->route('foundation.announcements.admin.index')->with('status', trans('foundation::announcements.admin.deleted'));
    }

    private function find(string $publicId): Announcement
    {
        return Announcement::query()->where('public_id', $publicId)->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>|null  $preview
     */
    private function form(?Announcement $announcement, array $values, ?array $preview = null): View
    {
        return view('foundation::announcements.admin.form', [
            'announcement' => $announcement,
            'values' => $values,
            'preview' => $preview,
            'timezone' => AnnouncementRequest::timezone(),
        ]);
    }
}
