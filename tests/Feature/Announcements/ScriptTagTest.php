<?php

namespace Miraqceed\Foundation\Tests\Feature\Announcements;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;
use Miraqceed\Foundation\Announcements\Announcements;
use Miraqceed\Foundation\Tests\TestCase;

/** 部品のスクリプトのタグ（@foundationAnnouncements・Announcements::scripts()）と、部品のファイルの経路 */
class ScriptTagTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('foundation.announcements.enabled', true);
    }

    private static function hash(string $file): string
    {
        return substr(sha1((string) file_get_contents(__DIR__.'/../../../resources/announcements/'.$file)), 0, 12);
    }

    private function expectedTag(string $extra = ''): string
    {
        return '<script type="module" src="'.url('/foundation/announcements/assets/announcements.js').'?id='.self::hash('announcements.js').'"'
            .' data-foundation-announcements data-endpoint="'.url('/foundation/announcements').'"'
            .' data-css="'.url('/foundation/announcements/assets/announcements.css').'?id='.self::hash('announcements.css').'"'
            .$extra.'></script>';
    }

    public function test_the_directive_prints_one_module_script_tag(): void
    {
        $this->assertSame($this->expectedTag(), Blade::render('@foundationAnnouncements'));
        $this->assertSame($this->expectedTag(), app(Announcements::class)->scripts()->toHtml());
    }

    public function test_the_endpoint_follows_the_path_setting(): void
    {
        config(['foundation.announcements.path' => '/x/notes/']);

        $this->assertStringContainsString('data-endpoint="'.url('/x/notes').'"', app(Announcements::class)->scripts()->toHtml());
    }

    public function test_the_vite_nonce_is_used_when_the_app_set_one(): void
    {
        Vite::useCspNonce('app-nonce');

        $this->assertSame($this->expectedTag(' nonce="app-nonce"'), Blade::render('@foundationAnnouncements'));
    }

    public function test_the_nonce_of_the_package_csp_is_used_in_its_requests(): void
    {
        // 既定の方針（web）は script-src に nonce を含む
        config(['foundation.security.enabled' => true]);
        Route::middleware(['web', 'foundation.security-headers'])->get('/script-tag-page', fn () => Blade::render('<head>@foundationAnnouncements</head>'));

        $response = $this->get('/script-tag-page')->assertOk();

        $csp = (string) ($response->headers->get('Content-Security-Policy') ?? $response->headers->get('Content-Security-Policy-Report-Only'));
        $this->assertMatchesRegularExpression("/'nonce-([^']+)'/", $csp);
        preg_match("/'nonce-([^']+)'/", $csp, $match);
        $this->assertStringContainsString(' nonce="'.$match[1].'"></script>', (string) $response->getContent());
    }

    public function test_the_component_files_are_served_with_their_types(): void
    {
        $js = $this->get('/foundation/announcements/assets/announcements.js?id='.self::hash('announcements.js'))->assertOk();
        $this->assertSame('text/javascript; charset=utf-8', $js->headers->get('Content-Type'));
        $this->assertStringContainsString('immutable', (string) $js->headers->get('Cache-Control'));
        $this->assertSame(file_get_contents(__DIR__.'/../../../resources/announcements/announcements.js'), $js->getContent());

        $css = $this->get('/foundation/announcements/assets/announcements.css?id='.self::hash('announcements.css'))->assertOk();
        $this->assertSame('text/css; charset=utf-8', $css->headers->get('Content-Type'));
        $this->assertSame([], $css->headers->getCookies());
    }

    public function test_the_tag_is_empty_when_the_routes_are_missing(): void
    {
        // 起動の後に設定だけを真にしても、経路がなければタグを出さない（壊れた URL を出さない）
        $routes = Route::getRoutes();
        $kept = new \Illuminate\Routing\RouteCollection;
        foreach ($routes as $route) {
            if ($route->getName() !== 'foundation.announcements.asset') {
                $kept->add($route);
            }
        }
        Route::setRoutes($kept);

        $this->assertSame('', Blade::render('@foundationAnnouncements'));
    }
}
