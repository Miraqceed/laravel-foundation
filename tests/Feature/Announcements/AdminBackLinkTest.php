<?php

namespace Miraqceed\Foundation\Tests\Feature\Announcements;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Miraqceed\Foundation\Announcements\Announcements;
use Miraqceed\Foundation\Tests\Support\AnnouncementReader;
use Miraqceed\Foundation\Tests\Support\CreatesAnnouncements;
use Miraqceed\Foundation\Tests\Support\RefreshesAnnouncementDatabase;
use Miraqceed\Foundation\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** 運営の画面の一番上の、アプリの管理画面へ戻る帯（foundation.announcements.admin.back_url・back_route・back_label） */
class AdminBackLinkTest extends TestCase
{
    use CreatesAnnouncements;
    use RefreshesAnnouncementDatabase;

    private const ADMIN = '/foundation/announcements-admin';

    private const BAR = '<nav class="fa-topbar"';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('foundation.announcements.enabled', true);
        $app['config']->set('foundation.announcements.timezone', 'Asia/Tokyo');
        $app['config']->set('app.locale', 'ja');
        $app['config']->set('app.url', 'https://app.example');
    }

    protected function defineRoutes($router): void
    {
        $router->get('/panel/home', fn () => 'home')->name('test.panel.home');
        $router->get('/panel/users/{user}', fn () => 'user')->name('test.panel.user');
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-03-15 00:30:00', 'UTC'));
        Gate::define('foundation.announcements.manage', fn ($user) => (int) $user->getAuthIdentifier() === 9);
    }

    private function open(string $uri): TestResponse
    {
        return $this->actingAs(AnnouncementReader::withId(9))->get($uri)->assertOk();
    }

    /** 帯のリンクの href と文字。帯がなければ null */
    private function backLink(TestResponse $response): ?array
    {
        $html = (string) $response->getContent();
        if (! str_contains($html, self::BAR)) {
            return null;
        }
        $this->assertMatchesRegularExpression('/<nav class="fa-topbar" aria-label="[^"]+">\s*<div class="fa-topbar-inner">\s*<a class="fa-back" href="[^"]*">/u', $html);
        preg_match('/<a class="fa-back" href="(?<href>[^"]*)"><span aria-hidden="true">‹<\/span> (?<label>[^<]*)<\/a>/u', $html, $match);

        return ['href' => html_entity_decode($match['href'] ?? ''), 'label' => $match['label'] ?? '', 'nav' => self::navLabel($html)];
    }

    private static function navLabel(string $html): string
    {
        preg_match('/<nav class="fa-topbar" aria-label="(?<label>[^"]+)">/u', $html, $match);

        return $match['label'] ?? '';
    }

    /** インラインのスクリプト・style・on… の属性がない（帯があっても、厳しい CSP の画面で動く） */
    private function assertNoInlineCode(TestResponse $response): void
    {
        $html = (string) $response->getContent();
        $this->assertDoesNotMatchRegularExpression('/<script\b/i', $html);
        $this->assertDoesNotMatchRegularExpression('/<style\b/i', $html);
        $this->assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html);
        $this->assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $html);
    }

    /** @return array<string, array{0: string}> */
    public static function pages(): array
    {
        return ['一覧' => ['index'], '作成' => ['create'], '編集' => ['edit'], '削除' => ['delete']];
    }

    private function uri(string $page): string
    {
        $id = $this->announcement()->public_id;

        return match ($page) {
            'index' => self::ADMIN,
            'create' => self::ADMIN.'/create',
            'edit' => self::ADMIN."/{$id}/edit",
            'delete' => self::ADMIN."/{$id}/delete",
        };
    }

    #[DataProvider('pages')]
    public function test_without_a_setting_no_bar_is_shown(string $page): void
    {
        $this->assertNull($this->backLink($this->open($this->uri($page))));
    }

    #[DataProvider('pages')]
    public function test_a_path_shows_the_bar_on_every_page(string $page): void
    {
        config(['foundation.announcements.admin.back_url' => '/admin']);

        $response = $this->open($this->uri($page));

        $this->assertSame(['href' => '/admin', 'label' => '管理画面へ戻る', 'nav' => '管理画面'], $this->backLink($response));
        $this->assertNoInlineCode($response);
    }

    public function test_the_bar_comes_before_main_and_the_link_back_to_the_list_stays(): void
    {
        config(['foundation.announcements.admin.back_url' => '/admin']);

        foreach (['edit', 'delete'] as $page) {
            $html = (string) $this->open($this->uri($page))->getContent();
            $bar = strpos($html, self::BAR);
            $this->assertNotFalse($bar, '帯がない');
            $this->assertLessThan(strpos($html, '<main class="fa-main">'), $bar);
            $this->assertStringContainsString('>一覧へ戻る</a>', $html);
        }
    }

    public function test_an_https_url_is_used_as_is(): void
    {
        config(['foundation.announcements.admin.back_url' => 'https://admin.example/panel?tab=1&x=2']);

        $response = $this->open(self::ADMIN);

        $this->assertSame('https://admin.example/panel?tab=1&x=2', $this->backLink($response)['href']);
        $response->assertSee('href="https://admin.example/panel?tab=1&amp;x=2"', escape: false);
    }

    public function test_a_route_name_is_resolved_and_wins_over_the_url(): void
    {
        // route() は要求のホストで絶対 URL を作る
        config(['foundation.announcements.admin.back_route' => 'test.panel.home']);
        $this->assertMatchesRegularExpression('#\Ahttps?://[^/]+/panel/home\z#', $this->backLink($this->open(self::ADMIN))['href']);

        config(['foundation.announcements.admin.back_url' => '/admin']);
        $this->assertMatchesRegularExpression('#\Ahttps?://[^/]+/panel/home\z#', $this->backLink($this->open(self::ADMIN))['href']);
    }

    public function test_the_label_can_be_set_and_is_escaped(): void
    {
        config([
            'foundation.announcements.admin.back_url' => '/admin',
            'foundation.announcements.admin.back_label' => '運営の<b>画面</b>へ',
        ]);

        $response = $this->open(self::ADMIN);

        $this->assertSame('運営の&lt;b&gt;画面&lt;/b&gt;へ', $this->backLink($response)['label']);
        $response->assertDontSee('<b>画面</b>', escape: false);
    }

    public function test_an_empty_label_falls_back_to_the_translation(): void
    {
        config([
            'foundation.announcements.admin.back_url' => '/admin',
            'foundation.announcements.admin.back_label' => '',
        ]);

        $this->assertSame('管理画面へ戻る', $this->backLink($this->open(self::ADMIN))['label']);
    }

    public function test_english_labels(): void
    {
        config(['foundation.announcements.admin.back_url' => '/admin']);
        app()->setLocale('en');

        $link = $this->backLink($this->open(self::ADMIN));

        $this->assertSame('Back to admin', $link['label']);
        $this->assertSame('Admin', $link['nav']);
    }

    public function test_empty_strings_mean_no_setting(): void
    {
        Log::spy();
        config(['foundation.announcements.admin.back_url' => '', 'foundation.announcements.admin.back_route' => '']);

        $this->assertNull($this->backLink($this->open(self::ADMIN)));
        Log::shouldNotHaveReceived('warning');
    }

    /** @return array<string, array{0: mixed}> */
    public static function badUrls(): array
    {
        return [
            'javascript:' => ['javascript:alert(1)'],
            'data:' => ['data:text/html,x'],
            'http:' => ['http://admin.example/'],
            '//host' => ['//evil.example/'],
            '逆斜線' => ['/\\evil.example/'],
            '利用者名' => ['https://user@admin.example/'],
            '相対の道' => ['panel/home'],
            '頭の空白' => [' /admin'],
            '改行' => ["/admin\nx"],
            '文字列でない' => [['/admin']],
        ];
    }

    #[DataProvider('badUrls')]
    public function test_a_bad_url_shows_no_bar_and_logs_a_warning_without_the_value(mixed $url): void
    {
        Log::spy();
        config(['foundation.announcements.admin.back_url' => $url]);

        $this->assertNull($this->backLink($this->open(self::ADMIN)));

        Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) use ($url) {
            return str_contains($message, 'foundation.announcements.admin.back_url')
                && ! str_contains($message.json_encode($context), is_string($url) ? trim($url) : '/admin');
        });
    }

    /** @return array<string, array{0: mixed}> */
    public static function badRoutes(): array
    {
        return [
            'ない経路' => ['test.panel.missing'],
            '引数が要る経路' => ['test.panel.user'],
            '文字列でない' => [['test.panel.home']],
        ];
    }

    #[DataProvider('badRoutes')]
    public function test_a_bad_route_shows_no_bar_and_logs_a_warning(mixed $route): void
    {
        Log::spy();
        config([
            'foundation.announcements.admin.back_route' => $route,
            'foundation.announcements.admin.back_url' => '/admin',
        ]);

        $this->assertNull($this->backLink($this->open(self::ADMIN)));

        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context) => str_contains($message, 'foundation.announcements.admin.back_route')
                && ! str_contains($message.json_encode($context), 'test.panel'),
        );
    }

    public function test_the_service_returns_the_link_for_apps_that_published_the_views(): void
    {
        $announcements = app(Announcements::class);
        $this->assertNull($announcements->adminBackLink());

        config(['foundation.announcements.admin.back_url' => '/admin']);
        $this->assertSame(['url' => '/admin', 'label' => '管理画面へ戻る'], $announcements->adminBackLink());
    }
}
