<?php

namespace Miraqceed\Foundation\Tests\Feature\Announcements;

use Miraqceed\Foundation\Announcements\Announcements;
use Miraqceed\Foundation\Tests\TestCase;

/** パッケージのファイルを返す経路：決めたファイルだけ・中身のハッシュが合えば長く覚えさせる・セッションを作らない */
class AssetRouteTest extends TestCase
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

    public function test_the_asset_url_carries_the_content_hash(): void
    {
        $this->assertSame(
            url('/foundation/announcements/assets/admin.css').'?id='.self::hash('admin.css'),
            app(Announcements::class)->assetUrl('admin.css'),
        );
    }

    public function test_a_matching_id_is_cached_for_a_year(): void
    {
        $response = $this->get('/foundation/announcements/assets/admin.css?id='.self::hash('admin.css'));

        $response->assertOk();
        $this->assertSame(file_get_contents(__DIR__.'/../../../resources/announcements/admin.css'), $response->getContent());
        $this->assertSame('text/css; charset=utf-8', $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $cache = (string) $response->headers->get('Cache-Control');
        foreach (['public', 'max-age=31536000', 'immutable'] as $directive) {
            $this->assertStringContainsString($directive, $cache);
        }
        $this->assertSame([], $response->headers->getCookies());
    }

    public function test_a_different_or_missing_id_is_not_cached(): void
    {
        foreach (['?id=000000000000', ''] as $query) {
            $response = $this->get('/foundation/announcements/assets/admin.css'.$query);

            $response->assertOk();
            $this->assertStringContainsString('no-cache', (string) $response->headers->get('Cache-Control'));
            $this->assertStringNotContainsString('immutable', (string) $response->headers->get('Cache-Control'));
        }
    }

    public function test_only_the_listed_files_are_served(): void
    {
        foreach (['other.css', 'admin.CSS', '..%2Fconfig%2Ffoundation.php', '%2e%2e%2f%2e%2e%2fconfig%2Ffoundation.php', '.htaccess', 'admin.css.bak'] as $name) {
            $this->get('/foundation/announcements/assets/'.$name)->assertNotFound();
        }
    }

    public function test_an_unlisted_name_cannot_make_an_asset_url(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        app(Announcements::class)->assetUrl('../config/foundation.php');
    }
}
