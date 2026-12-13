<?php

namespace Miraqceed\Foundation\Announcements\Http;

use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Miraqceed\Foundation\Announcements\Announcement;
use Miraqceed\Foundation\Announcements\Body;

/** 運営の画面の入力。日時は設定の時間帯の時刻（datetime-local）として受け、UTC にして書く */
final class AnnouncementRequest extends FormRequest
{
    /** datetime-local の値の形（秒は付くことがある） */
    public const INPUT_FORMATS = ['Y-m-d\TH:i', 'Y-m-d\TH:i:s'];

    public function authorize(): bool
    {
        // 権限は経路の can:foundation.announcements.manage で確認済み
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $dates = 'date_format:'.implode(',', self::INPUT_FORMATS);

        return [
            'title' => ['required', 'string', 'max:'.Body::TITLE_MAX],
            'body' => ['nullable', 'string'],
            'important' => ['nullable', 'boolean'],
            'starts_at' => ['required', $dates],
            'ends_at' => ['required', $dates, 'after:starts_at'],
            'status' => ['required', 'in:'.Announcement::DRAFT.','.Announcement::PUBLISHED],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $message = fn (string $key) => (string) trans('foundation::announcements.validation.'.$key);

        return [
            'title.required' => $message('title_required'),
            'title.string' => $message('title_required'),
            'title.max' => $message('title_max'),
            'starts_at.required' => $message('starts_at'),
            'starts_at.date_format' => $message('starts_at'),
            'ends_at.required' => $message('ends_at'),
            'ends_at.date_format' => $message('ends_at'),
            'ends_at.after' => $message('ends_after'),
            'status.required' => $message('status'),
            'status.in' => $message('status'),
        ];
    }

    /** @return list<\Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach (Body::problems((string) $this->input('body', '')) as $key) {
                $validator->errors()->add('body', (string) trans($key));
            }
            // 形は正しくても、夏時間の切り替えで設定の時間帯にない時刻は保存できない
            foreach (['starts_at', 'ends_at'] as $field) {
                $value = $this->input($field);
                if (is_string($value) && ! $validator->errors()->has($field) && self::tryToUtc($value) === null) {
                    $validator->errors()->add($field, (string) trans('foundation::announcements.validation.missing_time'));
                }
            }
        }];
    }

    /** 保存する値（UTC の時刻の文字） @return array<string, mixed> */
    public function attributesForSave(): array
    {
        return [
            'title' => (string) $this->validated('title'),
            'body' => str_replace(["\r\n", "\r"], "\n", (string) $this->validated('body', '')),
            'important' => $this->boolean('important'),
            'status' => (string) $this->validated('status'),
            'starts_at' => self::toUtc((string) $this->validated('starts_at')),
            'ends_at' => self::toUtc((string) $this->validated('ends_at')),
        ];
    }

    public static function timezone(): string
    {
        return (string) (config('foundation.announcements.timezone') ?? config('app.timezone') ?? 'UTC');
    }

    public static function toUtc(string $local): string
    {
        return self::tryToUtc($local) ?? throw new \InvalidArgumentException("日時の形が違います：{$local}");
    }

    /** 設定の時間帯の時刻として読めなければ null（形が違う・夏時間の切り替えでその時刻がない） */
    public static function tryToUtc(string $local): ?string
    {
        foreach (self::INPUT_FORMATS as $format) {
            try {
                $time = CarbonImmutable::createFromFormat('!'.$format, $local, self::timezone());
            } catch (InvalidFormatException) {
                // Carbon 3 は形が合わないと例外を投げる。次の形を試す
                continue;
            }
            // 存在しない時刻は前後へずれるので、書き戻して同じかで判別する
            if ($time !== null && $time->format($format) === $local) {
                return $time->utc()->format('Y-m-d H:i:s');
            }
        }

        return null;
    }

    /** UTC の時刻の文字を、入力欄の値（設定の時間帯の datetime-local）にする */
    public static function toInput(string $utc): string
    {
        return CarbonImmutable::parse($utc, 'UTC')->setTimezone(self::timezone())->format('Y-m-d\TH:i');
    }
}
