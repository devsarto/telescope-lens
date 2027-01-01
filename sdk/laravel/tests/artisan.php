<?php

// An artisan that is a program of its own, for ProgramTest: LENS_INBOX=... artisan.php command. SCHEDULE is the command
// that schedule:run has to start, and it starts this file again. With IN_BACKGROUND=1 it does not wait for it.

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\ServiceProvider;
use Lens\Laravel\LensServiceProvider;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;

require getenv('LENS_AUTOLOAD') ?: __DIR__ . '/../../../vendor/autoload.php';
define('ARTISAN_BINARY', __FILE__);
$_ENV = ['APP_ENV' => 'local', 'LENS_ENABLED' => 'true', 'LENS_INBOX' => getenv('LENS_INBOX'), 'LENS_IGNORE_COMMANDS' => 'ignored:*',
    'DB_CONNECTION' => 'testing', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync'] + $_ENV;

/** Three children, which end with exit() as they should. */
function fork_three(): void
{
    for ($i = 0; $i < 3; $i++) {
        if (pcntl_fork() === 0) {
            report(new RuntimeException('in a child'));
            exit(0);
        }
    }
    while (pcntl_wait($status) > 0);
}

final class ForkingJob implements ShouldQueue
{
    public function handle(): void
    {
        fork_three();
    }
}

/** Testbench's own throws what it should report. */
final class ReportingKernel extends Orchestra\Testbench\Foundation\Console\Kernel {}

final class Commands extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Kernel::class, ReportingKernel::class);
    }

    public function boot(): void
    {
        foreach (['', 'ignored:'] as $prefix) {
            Artisan::command($prefix . 'throws', fn () => throw new RuntimeException('disk is full'));
            Artisan::command($prefix . 'returns', fn (): int => 1);
            Artisan::command($prefix . 'exits', fn () => exit(1));
            Artisan::command($prefix . 'killed', fn () => posix_kill(getmypid(), SIGKILL));
        }
        Artisan::command('reports', function (): void {
            report(new RuntimeException('no paper'));
        });
        Artisan::command('reports-and-returns', function (): int {
            report(new RuntimeException('no paper'));

            return 1;
        });
        Artisan::command('reports-and-is-killed', function (): void {
            report(new RuntimeException('no paper'));
            posix_kill(getmypid(), SIGKILL);
        });
        Artisan::command('memory', function (): void {
            ini_set('memory_limit', '40M');
            for ($all = []; ; $all[] = str_repeat('x', 100_000));
        });
        Artisan::command('forks', function (): void {
            fork_three();
        });
        Artisan::command('job-forks', function (): void {
            dispatch(new ForkingJob);
        });
        if (($command = getenv('SCHEDULE')) !== false) {
            $task = $this->app->make(Schedule::class)->command($command);
            if (getenv('IN_BACKGROUND') === '1') {
                $task->runInBackground();
            }
        }
    }
}

$app = Orchestra\Testbench\Foundation\Application::create(options: [
    'extra' => ['providers' => [LensServiceProvider::class, Commands::class]],
]);
$kernel = $app->make(Kernel::class);
$status = $kernel->handle($input = new ArgvInput, new ConsoleOutput);
$kernel->terminate($input, $status);
exit($status);
