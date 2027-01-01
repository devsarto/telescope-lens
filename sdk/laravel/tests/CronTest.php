<?php

namespace Lens\Laravel\Tests;

use DateTimeZone;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Console\Scheduling\ScheduledTaskSkipReason;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class CronTest extends TestCase
{
    private Schedule $schedule;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        $this->schedule = $this->app->make(Schedule::class);
    }

    public function test_each_task_is_one_message(): void
    {
        $this->schedule->call(static fn () => DB::table('users')->count())->name('close the orders');
        $this->schedule->call(static fn () => throw new RuntimeException('disk is full'))->everyMinute();
        $this->schedule->call(static fn () => null)->name('at night')->timezone(new DateTimeZone('Europe/Berlin'))->when(static fn () => false);
        $this->schedule->exec('exit 3');
        $this->schedule->exec('true')->description('nothing');
        Artisan::call('schedule:run');
        $this->app->terminate();

        [$ok, $failed, $skipped, $exit, $true] = $this->messages();
        self::assertSame(['cron', 'close the orders', 'ok'], [$ok['kind'], $ok['name'], $ok['outcome']]);
        self::assertSame(['expression' => '* * * * *', 'time_zone' => 'UTC'], $ok['facts']);
        self::assertSame(['query'], array_column($ok['timeline'], 'type'));
        self::assertCount(1, $ok['queries']);
        self::assertStringStartsWith('Closure (CronTest.php:', $failed['name']);
        self::assertSame(['failed', ['disk is full']], [$failed['outcome'], array_column($failed['errors'], 'message')]);
        self::assertSame(['at night', 'skipped', 0], [$skipped['name'], $skipped['outcome'], $skipped['ms']]);
        self::assertSame(['expression' => '* * * * *', 'time_zone' => 'Europe/Berlin'], $skipped['facts']);
        self::assertSame(['exit 3', 'failed'], [$exit['name'], $exit['outcome']]);
        self::assertSame(['nothing', 'ok'], [$true['name'], $true['outcome']]);
        self::assertNotSame($ok['trace'], $failed['trace']);
    }

    public function test_a_task_whose_last_run_is_not_over_is_skipped(): void
    {
        $task = $this->schedule->call(static fn () => null)->name('slow')->withoutOverlapping();
        $task->mutex->create($task);
        Artisan::call('schedule:run');
        self::assertSame(['slow', 'skipped'], [($m = $this->message())['name'], $m['outcome']]);
    }

    public function test_a_task_that_another_server_ran(): void
    {
        if (! enum_exists(ScheduledTaskSkipReason::class)) {
            self::markTestSkipped('This Laravel does not say why it skips.');
        }
        $task = $this->schedule->call(static fn () => null)->name('once');
        event(new ScheduledTaskSkipped($task, ScheduledTaskSkipReason::RanOnAnotherServer));
        self::assertSame([], $this->messages());
        event(new ScheduledTaskSkipped($task, ScheduledTaskSkipReason::ConditionNotMet));
        self::assertSame('skipped', $this->message()['outcome']);
    }

    public function test_the_program_it_starts_gets_the_trace(): void
    {
        $file = $this->inbox . '-trace';
        $this->schedule->exec("sh -c 'printenv LENS_TRACE > {$file}'")->name('with a trace');
        Artisan::call('schedule:run');
        self::assertSame($this->message()['trace'], trim(file_get_contents($file)));
        self::assertArrayNotHasKey('LENS_TRACE', $_ENV);
        unlink($file);
    }

    public function test_a_task_in_the_background_is_counted_when_it_ends(): void
    {
        $task = $this->schedule->command('orders:close --force')->runInBackground();
        event(new ScheduledTaskStarting($task));
        [$trace, $startedAt] = [$_ENV['LENS_TRACE'], $_ENV['LENS_STARTED_AT']];
        event(new ScheduledTaskFinished($task, 0.01));
        self::assertSame([], $this->messages());

        // Another process, which got them from the first.
        putenv("LENS_TRACE={$trace}");
        putenv('LENS_STARTED_AT=' . ($startedAt - 5));
        try {
            $task->exitCode = 0;
            event(new ScheduledBackgroundTaskFinished($task));
        } finally {
            putenv('LENS_TRACE');
            putenv('LENS_STARTED_AT');
        }
        $m = $this->message();
        self::assertSame(['orders:close --force', 'ok', $trace], [$m['name'], $m['outcome'], $m['trace']]);
        self::assertGreaterThanOrEqual(5000, $m['ms']);
    }

    public function test_passwords_in_a_command_line(): void
    {
        $this->schedule->exec('mysqldump -u root -pS3cret shop')->when(false);
        $this->schedule->exec('curl', ['-u' => 'admin:hunter2', 'https://a.example/'])->when(false);
        $this->schedule->exec('curl -u admin:hunter https://a.example/')->when(false);
        $this->schedule->exec('PGPASSWORD=S3cret pg_dump -p 5432 shop')->when(false);
        Artisan::call('schedule:run');
        self::assertSame([
            'mysqldump -u root -p[redacted] shop', "curl -u='admin:[redacted]' 'https://a.example/'",
            'curl -u admin:[redacted] https://a.example/', 'PGPASSWORD=[redacted] pg_dump -p 5432 shop',
        ], array_column($this->messages(), 'name'));
    }

    public function test_names(): void
    {
        $this->schedule->call([new Report, 'send'])->everyMinute();
        $this->schedule->call(Report::class . '@send');
        $this->schedule->call(new Report);
        $this->schedule->command('lens:start --background')->when(false);
        $this->schedule->command('ignored:this --now')->when(false);
        Artisan::call('schedule:run');
        self::assertSame([Report::class . '@send', Report::class . '@send', Report::class], array_column($this->messages(), 'name'));
    }
}

final class Report
{
    public function send(): void {}

    public function __invoke(): void {}
}
