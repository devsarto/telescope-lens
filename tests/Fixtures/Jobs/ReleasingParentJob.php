<?php

namespace DevSarto\TelescopeLens\Tests\Fixtures\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;

/** Queues a child job, then fails its first attempt and is released to be tried again. */
class ReleasingParentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    public int $backoff = 30;

    public function handle(): void
    {
        if ($this->attempts() === 1) {
            ChildJob::dispatch()->onConnection('database');
            throw new RuntimeException('Warehouse API refused the batch');
        }
    }
}
