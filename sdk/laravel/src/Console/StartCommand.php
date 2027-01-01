<?php

namespace Lens\Laravel\Console;

use Illuminate\Console\Command;
use Lens\Laravel\Program\Lensd;
use Throwable;

final class StartCommand extends Command
{
    protected $signature = 'lens:start
        {--background : Start it on its own when it does not run yet, and return. For the scheduler, every minute}';

    protected $description = 'Run the Lens program, which reads what the application records';

    public function handle(): int
    {
        $lensd = new Lensd(config('lens'));
        try {
            return $this->start($lensd);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function start(Lensd $lensd): int
    {
        if (($problem = $lensd->problem()) !== null) {
            $this->error($problem);

            return self::FAILURE;
        }
        if ($this->option('background') && $lensd->isRunning()) {
            return self::SUCCESS;
        }
        if (! is_executable($lensd->program())) {
            $this->error("There is no program at {$lensd->program()} that this user can run. Run: php artisan lens:install");

            return self::FAILURE;
        }
        if (! function_exists('proc_open') && ($this->option('background') || ! function_exists('pcntl_exec'))) {
            $this->error('PHP cannot start programs here. Run: php artisan lens:install. It says what to change.');

            return self::FAILURE;
        }
        if (($problem = $lensd->isRunning() ? null : $lensd->dashboardProblem()) !== null) {
            $this->warn($problem);
        }
        if (! $this->option('background')) {
            if ($problem === null && ($address = $lensd->dashboard()) !== null) {
                $this->info("The dashboard: {$address}");
            }

            return $lensd->run();
        }
        if ($lensd->runInBackground()) {
            return self::SUCCESS;
        }
        $this->error("lensd did not start, or stopped at once. The end of {$lensd->log()} says why:");
        $this->line(implode('', array_slice(is_file($lensd->log()) ? file($lensd->log()) : [], -5)));

        return self::FAILURE;
    }
}
