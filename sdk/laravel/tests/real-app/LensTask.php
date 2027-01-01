<?php

// The job of the application that make.sh makes: for jobs.sh, and for the benchmark of jobs.

namespace App;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class LensTask implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;
    public int $timeout;

    public function __construct(public string $what)
    {
        // Only the one that takes too long: on a slow machine any other can need a second too.
        $this->timeout = $what === 'slow' ? 1 : 60;
    }

    public function handle(): void
    {
        DB::table('users')->count();
        Log::info("task {$this->what}");
        match ($this->what) {
            'flaky'    => $this->attempts() > 1 ?: throw new RuntimeException('flaky'),
            'fails'    => throw new RuntimeException('fails'),
            'gives-up' => $this->fail('gives up'),
            'slow'     => sleep(20),
            'memory'   => $this->fill(),
            'killed'   => posix_kill(getmypid(), SIGKILL),
            'exit'     => exit(0),
            default    => null,
        };
    }

    private function fill(): void
    {
        ini_set('memory_limit', '40M');
        for ($all = []; ; $all[] = str_repeat('x', 100_000));
    }
}
