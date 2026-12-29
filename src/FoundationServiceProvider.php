<?php

namespace Miraqceed\Foundation;

use Illuminate\Cache\RateLimiter;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\CachesConfiguration;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\Compilers\BladeCompiler;
use Laravel\Ai\Events\ClassificationFailed;
use Laravel\Ai\Events\Classified;
use Laravel\Ai\Events\Classifying;
use Laravel\Ai\Events\StartingStep;
use Laravel\Ai\Events\StepCompleted;
use Laravel\Ai\Events\StepFailed;
use Miraqceed\Foundation\Ai\AiGuard;
use Miraqceed\Foundation\Ai\AiRecorder;
use Miraqceed\Foundation\Ai\AiStore;
use Miraqceed\Foundation\Announcements\Announcements;
use Miraqceed\Foundation\Announcements\Routes as AnnouncementRoutes;
use Miraqceed\Foundation\Attempts\Attempts;
use Miraqceed\Foundation\Commands\CachePruneCommand;
use Miraqceed\Foundation\Commands\DataFilesCommand;
use Miraqceed\Foundation\Commands\DbTimezoneCommand;
use Miraqceed\Foundation\Commands\DeployCheckCommand;
use Miraqceed\Foundation\Commands\InstallCommand;
use Miraqceed\Foundation\Commands\IntegrityCheckCommand;
use Miraqceed\Foundation\Commands\IntegritySnapshotCommand;
use Miraqceed\Foundation\Commands\IntegrityViewsCommand;
use Miraqceed\Foundation\Commands\PostalCodesCommand;
use Miraqceed\Foundation\DataFiles\DataFiles;
use Miraqceed\Foundation\Failures\FailureReporter;
use Miraqceed\Foundation\Health\ConfiguredChecks;
use Miraqceed\Foundation\Http\LimitBodySize;
use Miraqceed\Foundation\Mail\AppUrlLinks;
use Miraqceed\Foundation\Mail\DisposableEmailDomains;
use Miraqceed\Foundation\Mail\DropReservedRecipients;
use Miraqceed\Foundation\Mail\MarkAutoSubmitted;
use Miraqceed\Foundation\Monitoring\Commands\RecordCommand;
use Miraqceed\Foundation\Monitoring\Commands\RetryAlertsCommand;
use Miraqceed\Foundation\Monitoring\Commands\WatchCommand;
use Miraqceed\Foundation\Monitoring\TaskRuns;
use Miraqceed\Foundation\Monitoring\WatchList;
use Miraqceed\Foundation\Privacy\DatabaseSessionHandlerWithoutIp;
use Miraqceed\Foundation\Privacy\KeyedRateLimiter;
use Miraqceed\Foundation\Queue\CronWorkers;
use Miraqceed\Foundation\Redaction\Redactor;
use Miraqceed\Foundation\RequestId\AssignRequestId;
use Miraqceed\Foundation\Security\CspReportController;
use Miraqceed\Foundation\Security\Nonce;
use Miraqceed\Foundation\Security\SecurityHeaders;
use Miraqceed\Foundation\TestSafety\GuardedConnectionFactory;
use Miraqceed\Foundation\Turnstile\VerifyTurnstile;
use Miraqceed\Foundation\TestSafety\TestDatabaseGuard;
use Miraqceed\Foundation\TwoFactor\TwoFactor;

class FoundationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(Nonce::class);
        $this->app->singleton(WatchList::class);
        $this->app->singleton(CronWorkers::class);
        $this->app->singleton(AiStore::class);
        // 設定の書き違いは、初めて取り出したときに InvalidRedactionConfig で分かる
        $this->app->singleton(Redactor::class, fn () => Redactor::fromConfig());
        $this->app->singleton(Attempts::class);
        // 使い捨てのメールの一覧は、1つのプロセスで1回だけ読む（約9,000行を検証のたびに読まない）
        $this->app->singleton(DisposableEmailDomains::class);
        $this->app->singleton(TwoFactor::class);
        $this->app->singleton(Announcements::class);
        $this->app->singleton(FailureReporter::class);
        // 外のデータのファイルの読む側の助け：解いた結果を、1つのプロセスで覚えて使い回す（種類は呼んだときに作る）
        $this->app->singleton(DataFiles::class);

        // mergeConfigFrom は浅い合併なので、アプリが一部だけ書いた配列（login の一部など）が
        // パッケージの既定を丸ごと消す。入れ子の鍵は再帰して合併する（アプリの値が勝つ）
        if (! ($this->app instanceof CachesConfiguration && $this->app->configurationIsCached())) {
            $config = $this->app->make('config');
            $config->set('foundation', self::mergeDefaults(
                require __DIR__.'/../config/foundation.php',
                $config->get('foundation', []),
            ));
        }

        // 回数の制限の鍵を APP_KEY の HMAC にする（foundation.privacy.keyed_rate_limiter。既定は偽で、RateLimiter はそのまま）。
        // singleton で結び付け直すと、遅れて読む CacheServiceProvider に上書きされるので extend にする。設定は作るときに読む
        $this->app->extend(RateLimiter::class, fn (RateLimiter $limiter, $app) => $app['config']->get('foundation.privacy.keyed_rate_limiter')
            ? KeyedRateLimiter::from($limiter)
            : $limiter);

        // テストの DB の守り。いつも登録し、テストの中のときだけ確かめる。
        // ほかのプロバイダーの boot が DB へつなぐ前に効くよう、register で登録する。
        // 主な口は接続を作る前の factory（reconnect・Event::fake()・::read でも PDO を開く前に止まる）
        $this->app->extend('db.factory', fn (ConnectionFactory $factory, $app) => new GuardedConnectionFactory($app, $factory));
        // 控え：factory を通らない接続（DB::extend の独自のドライバーなど）
        $this->app['events']->listen(ConnectionEstablished::class, function (ConnectionEstablished $event) {
            if (TestDatabaseGuard::runningTests()) {
                TestDatabaseGuard::check($event->connection);
            }
        });
    }

    /**
     * 連想配列は再帰して合併し、リスト（markers など）はアプリの値で置き換える。
     *
     * @param  array<string, mixed>  $defaults
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private static function mergeDefaults(array $defaults, array $overrides): array
    {
        foreach ($overrides as $key => $value) {
            // 空の配列（雛形の `'login' => []` など）は、既定が連想配列なら既定を保つ
            if ($value === [] && is_array($defaults[$key] ?? null) && ! array_is_list($defaults[$key])) {
                continue;
            }

            if (is_array($value) && isset($defaults[$key]) && is_array($defaults[$key])
                && ! array_is_list($value) && ! array_is_list($defaults[$key])) {
                $defaults[$key] = self::mergeDefaults($defaults[$key], $value);
            } else {
                $defaults[$key] = $value;
            }
        }

        return $defaults;
    }

    /** Laravel AI SDK が入っているか（試しで差し替えられるよう、ここだけで確かめる） */
    protected static function aiSdkInstalled(): bool
    {
        return class_exists(StartingStep::class);
    }

    /**
     * AI の費用の上限と記録の聞き手（SDK の知らせ → 呼ぶもの）
     *
     * @return array<class-string, array{class-string, string}>
     */
    private static function aiListeners(): array
    {
        return [
            StartingStep::class => [AiGuard::class, 'handleStartingStep'],
            Classifying::class => [AiGuard::class, 'handleClassifying'],
            StepCompleted::class => [AiRecorder::class, 'handleStepCompleted'],
            Classified::class => [AiRecorder::class, 'handleClassified'],
            StepFailed::class => [AiRecorder::class, 'handleStepFailed'],
            ClassificationFailed::class => [AiRecorder::class, 'handleClassificationFailed'],
        ];
    }

    public function boot(): void
    {
        // 別名はいつも登録する（無効のあいだは何もしない）。グループへは足さない
        $this->app['router']->aliasMiddleware('foundation.security-headers', SecurityHeaders::class);
        $this->app['router']->aliasMiddleware('foundation.request-id', AssignRequestId::class);
        $this->app['router']->aliasMiddleware('foundation.body-limit', LimitBodySize::class);
        // 付けた経路だけで働く（どこにも付けなければ何もしない）
        $this->app['router']->aliasMiddleware('foundation.turnstile', VerifyTurnstile::class);

        // 本文の上限は、優先の表で回数の制限より前に並べる（大きな本文を数えてから断らない）。掛けた経路でだけ効く。
        // アプリの withMiddleware() の表（priority([...]) で丸ごと書き換えるものも）は Kernel を作るときに当たるので、
        // 既に作られていれば今、まだならその後に足す（後に足せば、書き換えで消えない）
        $prioritize = function ($kernel): void {
            if (method_exists($kernel, 'addToMiddlewarePriorityBefore')) {
                $kernel->addToMiddlewarePriorityBefore([ThrottleRequests::class, ThrottleRequestsWithRedis::class], LimitBodySize::class);
            }
        };
        if ($this->app->resolved(HttpKernelContract::class)) {
            $prioritize($this->app->make(HttpKernelContract::class));
        }
        $this->app->afterResolving(HttpKernelContract::class, $prioritize);

        // テストの中だけ、Http::fake() に当たらない外への要求を送る前に止める（既定は偽。入れただけでは掛けない）。
        // 判定は DB の守りと同じ関数。試しごとにアプリを作り直すので、起動のたびに掛ける
        if (config('foundation.test_safety.prevent_stray_requests') && TestDatabaseGuard::runningTests()) {
            $this->app->make(HttpFactory::class)->preventStrayRequests();
        }

        // 検証の規則の文（foundation::validation.*）。アプリは lang/vendor/foundation で上書きできる
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'foundation');

        // 実在しない宛先を送る前に外す聞き手。いつも登録し、送るときに設定を読む（偽なら何もしない）
        $this->app['events']->listen(MessageSending::class, [DropReservedRecipients::class, 'handle']);
        // すべての送るメールに Auto-Submitted を足す聞き手。同じく、いつも登録し、送るときに設定を読む（偽なら何もしない）
        $this->app['events']->listen(MessageSending::class, [MarkAutoSubmitted::class, 'handle']);

        // 再設定・確認のリンクを APP_URL から作る。決めたときだけ登録する（既定は Laravel のまま、要求の Host から作る）。
        // アプリのプロバイダーはこの後に起動するので、アプリの createUrlUsing が勝つ
        if (config('foundation.mail.links_from_app_url')) {
            AppUrlLinks::register();
        }

        // database のセッションの表に訪問者の IP を書かない。決めたときだけ差し替える（既定は Laravel のまま）。
        // driver の名前は database のまま（PasswordSessions・deploy-check が名前を見る）。アプリのプロバイダーが後で
        // Session::extend('database', …) を書けば、アプリが勝つ
        if (config('foundation.privacy.sessions_without_ip')) {
            $this->callAfterResolving('session', function (SessionManager $manager): void {
                $manager->extend('database', fn ($app) => new DatabaseSessionHandlerWithoutIp(
                    $app['db']->connection($app['config']->get('session.connection')),
                    $app['config']->get('session.table'),
                    $app['config']->get('session.lifetime'),
                    $app,
                ));
            });
        }

        // 稼働の確かめで見るもの。書いたときだけ聞き手を足す（Laravel の既定の /up も DiagnosingHealth を出すので、そちらでも効く）。
        // 名前は起動のときに見ない（書き損じで本番の全部の要求を落とさない。確かめの中で NG になる）
        if ((array) config('foundation.health.checks', []) !== []) {
            $this->app['events']->listen(DiagnosingHealth::class, [ConfiguredChecks::class, 'handle']);
        }

        // 報告の口は web のグループの外（セッション・CSRF なし）。決めたときだけ登録する
        $report = config('foundation.security.report_route');
        if (is_string($report) && $report !== '') {
            // route:cache の後は経路がキャッシュから読まれるので登録しない
            if (! $this->app->routesAreCached()) {
                Route::post($report, CspReportController::class)->name('foundation.csp-report');
            }

            // 全体の TrimStrings・ConvertEmptyStringsToNull は JSON の本文を丸ごと解く（$request->json()）。
            // 8KB の上限より前に大きな本文を読ませないよう、この経路は飛ばす。
            // これはキャッシュされないので、route:cache のときもいつも登録する
            $skip = fn (Request $request) => $request->is(ltrim($report, '/'));
            TrimStrings::skipWhen($skip);
            ConvertEmptyStringsToNull::skipWhen($skip);
        }

        // watched() はいつも登録する。無効のあいだは印を付けるだけで、記録も見張りもしない
        Event::macro('watched', function (string $name, int $maxAgeMinutes) {
            /** @var Event $this */
            app(WatchList::class)->mark($this, $name, $maxAgeMinutes);

            return $this
                ->before(fn () => TaskRuns::started($name))
                ->onSuccess(fn () => TaskRuns::finished($name, true))
                ->onFailure(fn () => TaskRuns::finished($name, false));
        });

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/foundation.php' => config_path('foundation.php'),
            ], 'foundation-config');

            $this->publishes([
                __DIR__.'/../database/migrations' => database_path('migrations'),
            ], 'foundation-migrations');

            $this->publishes([
                __DIR__.'/../database/ai-migrations' => database_path('migrations'),
            ], 'foundation-ai-migrations');

            // 二段階の認証の列。自動では読み込まない（パッケージが users を勝手に変えない）
            $this->publishes([
                __DIR__.'/../database/two-factor-migrations' => database_path('migrations'),
            ], 'foundation-two-factor-migrations');

            $this->publishes([
                __DIR__.'/../database/one-time-code-migrations' => database_path('migrations'),
            ], 'foundation-one-time-code-migrations');

            $this->publishes([
                __DIR__.'/../database/machine-token-migrations' => database_path('migrations'),
            ], 'foundation-machine-token-migrations');

            $this->publishes([
                __DIR__.'/../database/email-change-migrations' => database_path('migrations'),
            ], 'foundation-email-change-migrations');

            $this->publishes([
                __DIR__.'/../database/notice-migrations' => database_path('migrations'),
            ], 'foundation-notice-migrations');

            $this->publishes([
                __DIR__.'/../database/announcement-migrations' => database_path('migrations'),
            ], 'foundation-announcement-migrations');

            $this->publishes([
                __DIR__.'/../resources/views/announcements' => resource_path('views/vendor/foundation/announcements'),
            ], 'foundation-announcement-views');

            $this->publishes([
                __DIR__.'/../lang' => $this->app->langPath('vendor/foundation'),
            ], 'foundation-lang');

            // Laravel の規則・認証・ページ送りの日本語の文。アプリの lang/ja に写す（既にあるファイルは上書きしない）。
            // 自動では読ませない：addPath() はアプリの lang より後に足され、アプリの訳を上書きするため
            $this->publishes([
                __DIR__.'/../lang-ja' => $this->app->langPath('ja'),
            ], 'foundation-lang-ja');

            // コマンドはいつも登録する（monitoring が無効なら何もしない）
            // foundation:cache-prune は schedule に入れない（入れるのはアプリ。入れただけでは何も消えない）
            // foundation:integrity-check・foundation:integrity-snapshot も schedule に入れない（入れるのはアプリ。Integrity::schedule()）。
            // foundation:integrity-views は、調べが流す画面の調べの子プロセス（内向き。隠してある）
            $this->commands([InstallCommand::class, CachePruneCommand::class, DataFilesCommand::class, DbTimezoneCommand::class, DeployCheckCommand::class, IntegrityCheckCommand::class, IntegritySnapshotCommand::class, IntegrityViewsCommand::class, PostalCodesCommand::class, RetryAlertsCommand::class, RecordCommand::class, WatchCommand::class]);
        }

        // マイグレーションは monitoring が有効なときだけ読み込む。
        // 無効でも `vendor:publish --tag=foundation-migrations` で写せる。
        // AI の費用の上限と記録の表も、有効なときだけ読み込む
        if (config('foundation.ai.enabled')) {
            $this->loadMigrationsFrom(__DIR__.'/../database/ai-migrations');

            // Laravel AI SDK の知らせを聞く。SDK の入っていないアプリでは何もしない
            if (static::aiSdkInstalled()) {
                foreach (self::aiListeners() as $event => $listener) {
                    $this->app['events']->listen($event, $listener);
                }
            }
        }

        // 1回だけ使える合言葉の表も、有効なときだけ読み込む
        if (config('foundation.one_time_codes.enabled')) {
            $this->loadMigrationsFrom(__DIR__.'/../database/one-time-code-migrations');
        }

        // 機械用のトークンの表も、有効なときだけ読み込む
        if (config('foundation.machine_tokens.enabled')) {
            $this->loadMigrationsFrom(__DIR__.'/../database/machine-token-migrations');
        }

        // メールアドレスの変更の表も、有効なときだけ読み込む（入れただけでは作らない）
        if (config('foundation.email_changes.enabled')) {
            $this->loadMigrationsFrom(__DIR__.'/../database/email-change-migrations');
        }

        // 知らせの印の表も、有効なときだけ読み込む
        if (config('foundation.notices.enabled')) {
            $this->loadMigrationsFrom(__DIR__.'/../database/notice-migrations');
        }

        // お知らせの部品のスクリプトのタグ。命令はいつも登録し、無効なら何も出さない（レイアウトに書いたままにできる）。
        // コンパイラーが作られたときに登録する（起動の時点で作ると、後から決めたコンパイル先の設定が効かなくなる）
        $this->callAfterResolving('blade.compiler', function (BladeCompiler $blade): void {
            $blade->directive('foundationAnnouncements', fn () => '<?php echo app(\\'.Announcements::class.'::class)->scripts(); ?>');
        });

        // お知らせの表と経路も、有効なときだけ（導入しただけでは作らない）。route:cache の後は経路をキャッシュから読む
        if (config('foundation.announcements.enabled')) {
            $this->loadMigrationsFrom(__DIR__.'/../database/announcement-migrations');
            // 運営の画面。アプリは resources/views/vendor/foundation で替えられる
            $this->loadViewsFrom(__DIR__.'/../resources/views', 'foundation');
            if (! $this->app->routesAreCached()) {
                AnnouncementRoutes::register();
            }
        }

        if (config('foundation.monitoring.enabled')) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

            // 見張りを入れ忘れると見張りが働かないので自動で入れる
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
                $event = $schedule->command('foundation:watch')
                    ->cron((string) config('foundation.monitoring.watch_cron', '0 * * * *'))
                    // 落ちたとき（kill・OOM）にロックが24時間残らないよう、期限は短くする（分）
                    ->withoutOverlapping(10);
                // schedule:pause（Laravel 13）で見張りも停止すると、定期の処理の停止に気付けない。Laravel 12 にはこのメソッドがない
                if (method_exists($event, 'evenWhenPaused')) {
                    $event->evenWhenPaused();
                }
            });
        }
    }
}
