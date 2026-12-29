<?php

namespace Miraqceed\Foundation\Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Miraqceed\Foundation\Queue\CronWorker;
use Miraqceed\Foundation\Tests\TestCase;

/**
 * Laravel 13 の schedule:pause の間も、見張り（foundation:watch）と CronWorker の worker は停止しない。
 * Laravel 12 には schedule:pause も evenWhenPaused() もないため、この試験を実行しない（12 で登録が失敗しないことは、ほかの試験が確認する）。
 */
class SchedulePausedTest extends TestCase
{
    /** @var list<string> 条件（when）が評価された処理の名前 */
    private array $reached = [];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('cache.default', 'array');
        $app['config']->set('foundation.monitoring.enabled', true);
        // 見張りを毎分にして、schedule:run のたびに実行の対象にする
        $app['config']->set('foundation.monitoring.watch_cron', '* * * * *');
        $app['config']->set('queue.default', 'database');
        $app['config']->set('queue.connections.database.retry_after', 90);
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (! method_exists(Event::class, 'evenWhenPaused')) {
            $this->markTestSkipped('この版の Laravel には schedule:pause がない（13 から）');
        }
    }

    public function test_the_watch_and_the_cron_worker_run_while_the_schedule_is_paused(): void
    {
        $this->scheduleTasks();
        $this->assertSame(0, Artisan::call('schedule:pause'));

        // schedule:run は、pause の判定を条件（when）の評価より前に行う。条件が評価された処理は、pause で停止していない
        $this->assertSame(['foundation:watch', 'queue:work'], $this->runSchedule());
    }

    public function test_a_task_without_even_when_paused_is_skipped_only_while_paused(): void
    {
        $this->scheduleTasks();

        // 対照：pause の前は、evenWhenPaused() のない処理の条件も評価される
        $this->assertSame(['app:other-task', 'foundation:watch', 'queue:work'], $this->runSchedule());

        // pause の間は、evenWhenPaused() のない処理だけが停止する
        $this->assertSame(0, Artisan::call('schedule:pause'));
        $this->assertSame(['foundation:watch', 'queue:work'], $this->runSchedule());

        $this->assertSame(0, Artisan::call('schedule:resume'));
        $this->assertSame(['app:other-task', 'foundation:watch', 'queue:work'], $this->runSchedule());
    }

    public function test_both_events_say_they_run_when_paused(): void
    {
        CronWorker::schedule();

        $events = $this->app->make(Schedule::class)->events();
        $this->assertCount(2, $events);
        foreach ($events as $event) {
            $this->assertTrue($event->runsWhenPaused(), (string) $event->command);
        }
    }

    /** 見張り（自動の登録）・worker・evenWhenPaused() のない処理に、名前を記録して偽を返す条件を付ける（実際のプロセスは起動しない） */
    private function scheduleTasks(): void
    {
        $schedule = $this->app->make(Schedule::class);
        CronWorker::schedule();
        $schedule->command('app:other-task')->everyMinute();

        foreach ($schedule->events() as $event) {
            $name = match (true) {
                str_contains((string) $event->command, 'foundation:watch') => 'foundation:watch',
                str_contains((string) $event->command, 'queue:work') => 'queue:work',
                default => 'app:other-task',
            };
            $event->when(function () use ($name): bool {
                $this->reached[] = $name;

                return false;
            });
        }
    }

    /** @return list<string> schedule:run を1回実行し、条件が評価された処理の名前を整列して返す */
    private function runSchedule(): array
    {
        $this->reached = [];
        $this->assertSame(0, Artisan::call('schedule:run'));
        sort($this->reached);

        return $this->reached;
    }
}
