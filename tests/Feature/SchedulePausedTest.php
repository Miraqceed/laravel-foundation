<?php

namespace Miraqceed\Foundation\Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Miraqceed\Foundation\Queue\CronWorker;
use Miraqceed\Foundation\Tests\TestCase;

/**
 * Laravel 13 の schedule:pause の間も、見張り（foundation:watch）と CronWorker の worker は止まらない。
 * 12 には schedule:pause も evenWhenPaused() もない（この試しは飛ばす。登録が 12 で落ちないことは、ほかの試しが 12 の組で見る）。
 */
class SchedulePausedTest extends TestCase
{
    /** @var list<string> 条件まで来た処理の名前 */
    private array $reached = [];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('cache.default', 'array');
        $app['config']->set('foundation.monitoring.enabled', true);
        // 見張りを毎分にして、schedule:run のたびに「今やる処理」に入れる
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

        // pause の関所は条件（when）より前にある。条件まで来た処理だけが、関所を越えた
        $this->assertSame(['foundation:watch', 'queue:work'], $this->runSchedule());
    }

    public function test_a_task_without_even_when_paused_is_skipped_only_while_paused(): void
    {
        $this->scheduleTasks();

        // 対照：止めていなければ、付けていない処理も条件まで来る（条件の見方が効いている）
        $this->assertSame(['app:other-task', 'foundation:watch', 'queue:work'], $this->runSchedule());

        // 止めると、付けていない処理だけが飛ばされる（pause がこの試しで効いている）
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

    /** 見張り（自動）・worker・付けていない処理を並べ、どれにも「名前を覚えて偽を返す」条件を付ける（本物のプロセスは起こさない） */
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

    /** @return list<string> schedule:run を1回流して、条件まで来た処理の名前（並べ替えて） */
    private function runSchedule(): array
    {
        $this->reached = [];
        $this->assertSame(0, Artisan::call('schedule:run'));
        sort($this->reached);

        return $this->reached;
    }
}
