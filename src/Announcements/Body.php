<?php

namespace Miraqceed\Foundation\Announcements;

/**
 * お知らせの本文を「部分の並び」に解く（本文を HTML にしない。部品は textContent と createElement だけで描く）。
 *
 * - 改行は br（3つ以上続く改行は2つにまとめる。頭と終わりの改行は落とす）
 * - `[文字](URL)` と、文の中にそのまま書いた `https://…` はリンク
 * - 許す URL は https: の絶対 URL と、`/` で始まり `//` で始まらない同じサイトの道だけ。ほかは文字のまま
 *
 * 解析はここの1か所だけ（利用者の API・運営の画面のプレビューが同じ結果を使う）
 */
final class Body
{
    public const MAX_LENGTH = 1000;

    public const MAX_LINKS = 5;

    public const TITLE_MAX = 100;

    /** `[文字](URL)`（URL の中の括弧は1段の対まで）、または文の中の https://… */
    private const PATTERN = '/\[(?<text>[^\[\]\n]+)\]\((?<url>(?:[^\s()]|\([^\s()]*\))*)\)|(?<bare>https:\/\/[!#-&(-;=?-~]+)/u';

    /** 本文に書いた形の `[文字](` の数（許さない URL を運営に知らせるため） */
    private const MARKDOWN_START = '/\[[^\[\]\n]+\]\(/u';

    /**
     * @return list<array{t: 'text'|'br'|'link', v?: string, href?: string, external?: bool}>
     */
    public static function parse(string $body, string $appUrl): array
    {
        return self::scan($body, $appUrl)['parts'];
    }

    /**
     * 保存の前の確認。翻訳の鍵の並び（空なら問題なし）
     *
     * @return list<string>
     */
    public static function problems(string $body): array
    {
        $problems = [];
        $normalized = self::normalizeNewlines($body);
        if (mb_strlen($normalized) > self::MAX_LENGTH) {
            $problems[] = 'foundation::announcements.validation.too_long';
        }

        $scan = self::scan($body, 'https://app.invalid');
        $links = count(array_filter($scan['parts'], fn (array $part) => $part['t'] === 'link'));
        if ($links > self::MAX_LINKS) {
            $problems[] = 'foundation::announcements.validation.too_many_links';
        }
        if ($scan['rejected'] > 0) {
            $problems[] = 'foundation::announcements.validation.bad_link';
        }

        return $problems;
    }

    /** @return array{parts: list<array<string, mixed>>, rejected: int} */
    private static function scan(string $body, string $appUrl): array
    {
        $appHost = strtolower((string) parse_url($appUrl, PHP_URL_HOST));
        $text = trim((string) preg_replace("/\n{3,}/", "\n\n", self::normalizeNewlines($body)), "\n");

        $parts = [];
        $markdownLinks = 0;
        $markdownStarts = 0;
        foreach ($text === '' ? [] : explode("\n", $text) as $index => $line) {
            if ($index > 0) {
                $parts[] = ['t' => 'br'];
            }
            $markdownStarts += preg_match_all(self::MARKDOWN_START, $line);
            $markdownLinks += self::scanLine($line, $appHost, $parts);
        }

        return ['parts' => self::mergeText($parts), 'rejected' => $markdownStarts - $markdownLinks];
    }

    /**
     * 1行を解いて $parts に追加する。リンクにできた `[文字](URL)` の数を返す
     *
     * @param  list<array<string, mixed>>  $parts
     */
    private static function scanLine(string $line, string $appHost, array &$parts): int
    {
        $markdownLinks = 0;
        $offset = 0;
        while (preg_match(self::PATTERN, $line, $match, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, $offset) === 1) {
            [$whole, $start] = $match[0];
            if ($start > $offset) {
                $parts[] = ['t' => 'text', 'v' => substr($line, $offset, $start - $offset)];
            }

            if ($match['bare'][0] === null) {
                $url = $match['url'][0];
                if (self::allowedUrl($url)) {
                    $parts[] = self::link($match['text'][0], $url, $appHost);
                    $markdownLinks++;
                } else {
                    $parts[] = ['t' => 'text', 'v' => $whole];
                }
                $offset = $start + strlen($whole);

                continue;
            }

            $url = self::trimTrailing($whole);
            // `](https://…` は閉じない・許さない URL の `[文字](…)` の残り。文の中の URL として拾い上げない
            $afterBracket = $start >= 2 && substr($line, $start - 2, 2) === '](';
            $parts[] = ! $afterBracket && self::allowedUrl($url)
                ? self::link($url, $url, $appHost)
                : ['t' => 'text', 'v' => $url];
            $offset = $start + strlen($url);
        }

        if ($offset < strlen($line)) {
            $parts[] = ['t' => 'text', 'v' => substr($line, $offset)];
        }

        return $markdownLinks;
    }

    /** 文の中の URL の後ろの句読点と、対にならない閉じ括弧を落とす */
    private static function trimTrailing(string $url): string
    {
        while ($url !== '') {
            $last = $url[-1];
            if (str_contains(".,;:!?'", $last)
                || ($last === ')' && substr_count($url, ')') > substr_count($url, '('))
                || ($last === ']' && substr_count($url, ']') > substr_count($url, '['))) {
                $url = substr($url, 0, -1);

                continue;
            }
            break;
        }

        return $url;
    }

    /**
     * 許す URL：https: の絶対 URL（ホストあり・利用者名なし）と、`/` で始まり `//` で始まらない道。
     * 本文のリンクと、運営の画面の戻る帯の back_url（Announcements::adminBackLink()）が使う1か所
     */
    public static function allowedUrl(string $url): bool
    {
        // 制御文字・空白・逆斜線（ブラウザは `/\host` を `//host` と読む）
        if ($url === '' || preg_match('/[\x00-\x20\x7F\\\\]/', $url) === 1) {
            return false;
        }
        if ($url[0] === '/') {
            return ! str_starts_with($url, '//');
        }

        $parts = parse_url($url);

        return is_array($parts)
            && strtolower($parts['scheme'] ?? '') === 'https'
            && ($parts['host'] ?? '') !== ''
            && ! isset($parts['user'])
            && ! isset($parts['pass'])
            && preg_match('/^https:\/\//i', $url) === 1;
    }

    /** @return array{t: 'link', v: string, href: string, external: bool} */
    private static function link(string $text, string $url, string $appHost): array
    {
        $external = $url[0] !== '/' && strtolower((string) parse_url($url, PHP_URL_HOST)) !== $appHost;

        return ['t' => 'link', 'v' => $text, 'href' => $url, 'external' => $external];
    }

    /**
     * @param  list<array<string, mixed>>  $parts
     * @return list<array<string, mixed>>
     */
    private static function mergeText(array $parts): array
    {
        $merged = [];
        foreach ($parts as $part) {
            $last = array_key_last($merged);
            if ($part['t'] === 'text' && $last !== null && $merged[$last]['t'] === 'text') {
                $merged[$last]['v'] .= $part['v'];

                continue;
            }
            $merged[] = $part;
        }

        return $merged;
    }

    private static function normalizeNewlines(string $body): string
    {
        return str_replace(["\r\n", "\r"], "\n", $body);
    }
}
