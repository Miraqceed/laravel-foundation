<?php

namespace Miraqceed\Foundation\Tests\Unit\Announcements;

use Miraqceed\Foundation\Announcements\Body;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 本文の解析：改行・リンクの2つの書き方・許す URL だけをリンクにする（ほかは文字のまま）。
 * ドメインは予約のもの（example.com・.example・.invalid）だけ
 */
class BodyTest extends TestCase
{
    private const APP = 'https://app.example';

    private static function text(string $v): array
    {
        return ['t' => 'text', 'v' => $v];
    }

    private static function br(): array
    {
        return ['t' => 'br'];
    }

    private static function link(string $v, string $href, bool $external): array
    {
        return ['t' => 'link', 'v' => $v, 'href' => $href, 'external' => $external];
    }

    public function test_a_newline_is_a_break(): void
    {
        $this->assertSame([self::text('a'), self::br(), self::text('b')], Body::parse("a\nb", self::APP));
        $this->assertSame([self::text('a'), self::br(), self::text('b')], Body::parse("a\r\nb", self::APP));
    }

    public function test_three_or_more_newlines_become_two_breaks(): void
    {
        $this->assertSame([self::text('a'), self::br(), self::br(), self::text('b')], Body::parse("a\n\n\n\nb", self::APP));
    }

    public function test_newlines_at_the_start_and_the_end_are_dropped(): void
    {
        $this->assertSame([self::text('a')], Body::parse("\n\na\n", self::APP));
    }

    public function test_an_empty_body_has_no_parts(): void
    {
        $this->assertSame([], Body::parse('', self::APP));
    }

    public function test_a_markdown_link_to_another_site_is_external(): void
    {
        $this->assertSame(
            [self::text('続きは'), self::link('詳しく', 'https://example.com/x', true), self::text('へ')],
            Body::parse('続きは[詳しく](https://example.com/x)へ', self::APP),
        );
    }

    public function test_links_to_the_same_site_are_not_external(): void
    {
        $this->assertSame([self::link('x', '/help', false)], Body::parse('[x](/help)', self::APP));
        $this->assertSame([self::link('x', 'https://app.example/help', false)], Body::parse('[x](https://app.example/help)', self::APP));
        $this->assertSame([self::link('x', 'https://APP.example/help', false)], Body::parse('[x](https://APP.example/help)', self::APP));
    }

    public function test_a_bare_https_url_is_a_link_without_trailing_punctuation(): void
    {
        $this->assertSame(
            [self::text('案内：'), self::link('https://example.com/a?b=1', 'https://example.com/a?b=1', true), self::text('。')],
            Body::parse('案内：https://example.com/a?b=1。', self::APP),
        );
        $this->assertSame(
            [self::text('（'), self::link('https://example.com/a', 'https://example.com/a', true), self::text('）を見る')],
            Body::parse('（https://example.com/a）を見る', self::APP),
        );
        $this->assertSame(
            [self::text('see '), self::link('https://example.com/a', 'https://example.com/a', true), self::text('.')],
            Body::parse('see https://example.com/a.', self::APP),
        );
        // 文字が続いても、ASCII でない字で URL は終わる
        $this->assertSame(
            [self::link('https://example.com/a', 'https://example.com/a', true), self::text('です')],
            Body::parse('https://example.com/aです', self::APP),
        );
    }

    public function test_a_url_with_parentheses_keeps_the_balanced_ones(): void
    {
        $this->assertSame(
            [self::link('x', 'https://example.com/a_(b)', true)],
            Body::parse('[x](https://example.com/a_(b))', self::APP),
        );
        $this->assertSame(
            [self::text('('), self::link('https://example.com/a_(b)', 'https://example.com/a_(b)', true), self::text(')')],
            Body::parse('(https://example.com/a_(b))', self::APP),
        );
    }

    /** @return array<string, array{string}> */
    public static function notLinks(): array
    {
        return [
            'javascript' => ['[x](javascript:alert(1))'],
            '大文字の混ざった javascript' => ['[x](JaVaScRiPt:alert(1))'],
            'data' => ['[x](data:text/html,<b>x</b>)'],
            'vbscript' => ['[x](vbscript:msgbox(1))'],
            'http' => ['[x](http://example.com)'],
            '//host' => ['[x](//evil.example)'],
            '/\\host' => ['[x](/\\evil.example)'],
            '相対の道' => ['[x](help)'],
            '利用者名とパスワード' => ['[x](https://user:pass@example.com)'],
            '利用者名だけ' => ['[x](https://user@example.com)'],
            '改行' => ["[x](https://exa\nmple.com)"],
            'タブ' => ["[x](https://exa\tmple.com)"],
            'NUL' => ["[x](https://exa\x00mple.com)"],
            'DEL' => ["[x](https://exa\x7fmple.com)"],
            '空白' => ['[x](https:// example.com)'],
            'ホストなし' => ['[x](https://)'],
            '閉じない' => ['[x](https://example.com'],
            '逆斜線' => ['[x](https://example.com\\@evil.example)'],
        ];
    }

    #[DataProvider('notLinks')]
    public function test_disallowed_urls_stay_as_text(string $body): void
    {
        $parts = Body::parse($body, self::APP);

        $this->assertSame([], array_values(array_filter($parts, fn (array $part) => $part['t'] === 'link')), json_encode($parts));
        $this->assertSame(str_replace(["\r\n", "\r", "\n"], '', $body), implode('', array_map(fn (array $part) => $part['v'] ?? '', $parts)));
    }

    public function test_html_is_plain_text(): void
    {
        $this->assertSame([self::text('<script>alert(1)</script>')], Body::parse('<script>alert(1)</script>', self::APP));
        $this->assertSame([self::text('"><img src=x onerror=alert(1)>')], Body::parse('"><img src=x onerror=alert(1)>', self::APP));
        $this->assertSame([self::text('a & b')], Body::parse('a & b', self::APP));
    }

    public function test_a_nested_link_links_only_the_inner_one(): void
    {
        $this->assertSame(
            [self::text('['), self::link('x', 'https://example.com/a', true), self::text('](https://example.com/b)')],
            Body::parse('[[x](https://example.com/a)](https://example.com/b)', self::APP),
        );
    }

    public function test_full_width_brackets_are_not_a_markdown_link_but_the_bare_url_is(): void
    {
        $this->assertSame(
            [self::text('［x］（'), self::link('https://example.com', 'https://example.com', true), self::text('）')],
            Body::parse('［x］（https://example.com）', self::APP),
        );
    }

    public function test_https_alone_is_not_a_link(): void
    {
        $this->assertSame([self::text('https:// を使う')], Body::parse('https:// を使う', self::APP));
    }

    public function test_problems_are_empty_for_a_good_body(): void
    {
        $this->assertSame([], Body::problems(str_repeat('あ', 1000)));
        $this->assertSame([], Body::problems('[a](https://example.com) https://example.com/b'));
    }

    public function test_a_body_over_1000_characters_is_too_long(): void
    {
        $this->assertSame(['foundation::announcements.validation.too_long'], Body::problems(str_repeat('あ', 1001)));
    }

    public function test_more_than_five_links_is_too_many(): void
    {
        $five = str_repeat('https://example.com/a ', 5);

        $this->assertSame([], Body::problems($five));
        $this->assertSame(['foundation::announcements.validation.too_many_links'], Body::problems($five.'[x](/b)'));
    }

    public function test_a_markdown_link_with_a_disallowed_url_is_a_problem(): void
    {
        $this->assertSame(['foundation::announcements.validation.bad_link'], Body::problems('[x](javascript:alert(1))'));
        $this->assertSame(['foundation::announcements.validation.bad_link'], Body::problems('[x](http://example.com)'));
        $this->assertSame(['foundation::announcements.validation.bad_link'], Body::problems('[x](https://example.com'));
    }

    public function test_the_limits_are_fixed(): void
    {
        $this->assertSame(1000, Body::MAX_LENGTH);
        $this->assertSame(5, Body::MAX_LINKS);
        $this->assertSame(100, Body::TITLE_MAX);
    }
}
