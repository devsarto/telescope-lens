<?php

namespace DevSarto\TelescopeLens\Tests\Fixtures\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Fails its first attempt, is released with a backoff, and succeeds on the second. */
class FlakyJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    public int $backoff = 30;

    public function handle(): void
    {
        DB::connection('testing')->select("select 'flaky attempt'");

        if ($this->attempts() === 1) {
            throw new RuntimeException('Rate limited by the carrier');
        }
    }
}
