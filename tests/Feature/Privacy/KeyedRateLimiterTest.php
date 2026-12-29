<?php

namespace Miraqceed\Foundation\Tests\Feature\Privacy;

use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Laravel\Fortify\FortifyServiceProvider;
use Laravel\Fortify\LoginRateLimiter;
use Miraqceed\Foundation\Attempts\Attempts;
use Miraqceed\Foundation\Attempts\Limit as AttemptLimit;
use Miraqceed\Foundation\Attempts\TooManyAttempts;
use Miraqceed\Foundation\Privacy\KeyedRateLimiter;
use Miraqceed\Foundation\Testing\RawIp;
use Miraqceed\Foundation\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * foundation.privacy.keyed_rate_limiter：回数の制限の鍵が、キャッシュの表にすべて APP_KEY の HMAC で入る。数えは効き続ける
 */
class KeyedRateLimiterTest extends TestCase
{
    private const VISITOR_IP = '203.0.113.7';

    private const EMAIL = 'alice@example.test';

    /**
     * Fortify は実際のアプリと同じく読み込む。1.45 から LoginRateLimiter は、FortifyServiceProvider が容器に結び付ける
     * StatefulGuard で利用者を引いて鍵を作る（読み込まないと StatefulGuard を引けずに落ちる）
     */
    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), FortifyServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('foundation.privacy.keyed_rate_limiter', true);
        $app['config']->set('cache.default', 'database');
        $app['config']->set('auth.providers.users.model', User::class);
    }

    protected function defineRoutes($router): void
    {
        RateLimiter::for('contact', fn (Request $request) => Limit::perMinute(2)->by($request->ip()));

        $router->get('/test/plain', fn () => 'ok')->middleware('throttle:2,1');
        $router->get('/test/named', fn () => 'ok')->middleware('throttle:contact');
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('cache');
        Schema::create('cache', function ($table) {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration');
        });
        Cache::forgetDriver('database');

        Schema::dropIfExists('users');
        Schema::create('users', function ($table) {
            $table->id();
            $table->string('email')->unique();
            $table->string('password');
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('cache');
        Schema::dropIfExists('users');

        parent::tearDown();
    }

    /** @return list<string> */
    private function cacheKeys(): array
    {
        return DB::table('cache')->pluck('key')->map(fn ($key) => (string) $key)->all();
    }

    /**
     * キャッシュの表の鍵が、どれも HMAC の形で、IP も、秘密のない sha1・md5 の値も入っていない
     *
     * @param  list<string>  $forbidden
     */
    private function assertOnlyKeyedKeys(array $forbidden): void
    {
        $keys = $this->cacheKeys();
        $this->assertNotSame([], $keys, '数えが表に入っていない');

        foreach ($keys as $key) {
            $this->assertMatchesRegularExpression('/foundation-limiter:[0-9a-f]{64}(:timer)?\z/', $key);
            foreach ($forbidden as $value) {
                $this->assertStringNotContainsString($value, $key);
            }
        }

        RawIp::assertNotStored(self::VISITOR_IP);
    }

    public function test_the_container_rate_limiter_is_replaced(): void
    {
        $this->assertInstanceOf(KeyedRateLimiter::class, app(CacheRateLimiter::class));

        // 作り直しても差し替わる（extend は遅れて読む CacheServiceProvider の後でも効く）
        $this->app->forgetInstance(CacheRateLimiter::class);
        RateLimiter::clearResolvedInstance(CacheRateLimiter::class);
        $this->assertInstanceOf(KeyedRateLimiter::class, app(CacheRateLimiter::class));
    }

    public function test_the_plain_throttle_for_guests_still_limits_and_leaves_no_ip_in_the_keys(): void
    {
        $visit = fn () => $this->withServerVariables(['REMOTE_ADDR' => self::VISITOR_IP])->get('/test/plain');

        $visit()->assertOk();
        $visit()->assertOk();
        $visit()->assertStatus(429);

        // Laravel の鍵は sha1(ドメイン|IP)。ドメインのない経路では '|'.IP
        $this->assertOnlyKeyedKeys([self::VISITOR_IP, sha1('|'.self::VISITOR_IP)]);
    }

    public function test_a_named_limit_by_ip_still_limits_and_leaves_no_ip_in_the_keys(): void
    {
        $visit = fn () => $this->withServerVariables(['REMOTE_ADDR' => self::VISITOR_IP])->get('/test/named');

        $visit()->assertOk();
        $visit()->assertOk();
        $visit()->assertStatus(429);

        // 名前の付いた制限の鍵は md5(名前.鍵)
        $this->assertOnlyKeyedKeys([self::VISITOR_IP, md5('contact'.self::VISITOR_IP)]);
    }

    /** @return array<string, array{bool}> */
    public static function loginEmails(): array
    {
        return [
            // Fortify 1.45 から、鍵は「user:<id>|IP」（それより前は「メールアドレス|IP」）
            '登録のあるメールアドレス' => [true],
            // 鍵は「メールアドレス|IP」
            '登録のないメールアドレス' => [false],
        ];
    }

    #[DataProvider('loginEmails')]
    public function test_fortify_login_rate_limiter_still_limits_and_leaves_no_ip_or_email_in_the_keys(bool $registered): void
    {
        $userId = $registered
            ? DB::table('users')->insertGetId(['email' => self::EMAIL, 'password' => 'not-a-real-hash'])
            : null;

        // Fortify の EnsureLoginIsNotThrottled と同じく容器から引く（容器の RateLimiter が KeyedRateLimiter に差し替わっている）
        $limiter = app(LoginRateLimiter::class);
        $request = Request::create('/login', 'POST', ['email' => self::EMAIL], server: ['REMOTE_ADDR' => self::VISITOR_IP]);

        // 2通りが、それぞれの形の生の鍵を通ることを確かめる。Fortify の resolveUser() は表・モデル・guard の誤りを
        // 握りつぶして null を返すので、組み立てがずれると「登録のある」組が黙って「登録のない」組と同じ試しになる。
        // throttleKeyFor() は 1.45 から。それより前の版（鍵はいつも「メールアドレス|IP」）では、この確かめだけを飛ばす
        if (method_exists($limiter, 'throttleKeyFor')) {
            $this->assertSame(
                ($registered ? 'user:'.$userId : self::EMAIL).'|'.self::VISITOR_IP,
                $limiter->throttleKeyFor($request),
            );
        }

        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse($limiter->tooManyAttempts($request));
            $limiter->increment($request);
        }
        $this->assertTrue($limiter->tooManyAttempts($request));
        $this->assertGreaterThan(0, $limiter->availableIn($request));

        // Fortify の鍵は「メールアドレス|IP」か「user:<id>|IP」をそのまま使う
        $this->assertOnlyKeyedKeys([self::VISITOR_IP, self::EMAIL]);

        $limiter->clear($request);
        $this->assertFalse($limiter->tooManyAttempts($request));
    }

    public function test_attempts_counted_by_the_package_are_read_by_the_rate_limiter(): void
    {
        $limit = new AttemptLimit('t:keyed', 2, 60);
        $attempts = app(Attempts::class);

        $attempts->attempt([$limit], fn () => false);
        $attempts->attempt([$limit], fn () => false);

        // 足す側（AttemptCounter）と読む側（RateLimiter の facade）の鍵が同じ
        $this->assertSame(2, (int) RateLimiter::attempts('t:keyed'));
        $this->assertTrue(RateLimiter::tooManyAttempts('t:keyed', 2));

        try {
            $attempts->attempt([$limit], function (): bool {
                $this->fail('上限に達しているのに照合へ進んだ');
            });
            $this->fail('TooManyAttempts が出なかった');
        } catch (TooManyAttempts) {
            // 期待どおり
        }

        $this->assertOnlyKeyedKeys(['t:keyed']);
    }

    public function test_methods_that_clean_the_key_twice_still_find_the_count(): void
    {
        // remaining() と clear() は、RateLimiter の中で鍵を2回通す
        RateLimiter::hit('t:twice', 60);
        RateLimiter::hit('t:twice', 60);

        $this->assertSame(3, RateLimiter::remaining('t:twice', 5));

        RateLimiter::clear('t:twice');

        $this->assertSame(0, (int) RateLimiter::attempts('t:twice'));
        $this->assertSame(0, RateLimiter::availableIn('t:twice'));
        $this->assertSame([], $this->cacheKeys());
    }

    public function test_named_limiters_registered_before_the_replacement_are_kept(): void
    {
        $base = new CacheRateLimiter(Cache::store('array'));
        $base->for('kept', fn () => Limit::perMinute(1));

        $keyed = KeyedRateLimiter::from($base);

        $this->assertNotNull($keyed->limiter('kept'));
        $keyed->hit('t:store', 60);
        $this->assertSame(1, (int) $base->attempts($keyed->cleanRateLimiterKey('t:store')));
    }

    public function test_an_empty_app_key_stops_instead_of_falling_back_to_raw_keys(): void
    {
        config(['app.key' => '']);

        try {
            RateLimiter::hit('t:no-key', 60);
            $this->fail('APP_KEY が空なのに数えた');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('APP_KEY', $e->getMessage());
        }

        $this->assertSame([], $this->cacheKeys());
    }

    public function test_the_key_changes_with_the_app_key(): void
    {
        $before = app(CacheRateLimiter::class)->cleanRateLimiterKey('t:rotate');

        config(['app.key' => 'base64:'.base64_encode(str_repeat('u', 32))]);

        $this->assertNotSame($before, app(CacheRateLimiter::class)->cleanRateLimiterKey('t:rotate'));
    }
}
