<?php

namespace DevSarto\TelescopeLens\Tests\Fixtures\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;

/** Tried twelve times, more than the attempts a job keeps under their own key, and never works. */
class StubbornJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 12;

    public int $backoff = 0;

    public function handle(): void
    {
        throw new RuntimeException('Still down');
    }
}
