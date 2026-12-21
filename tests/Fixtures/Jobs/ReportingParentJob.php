<?php

namespace DevSarto\TelescopeLens\Tests\Fixtures\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;

/** Queues a child job, then reports a problem it recovered from, and finishes. */
class ReportingParentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function handle(): void
    {
        ChildJob::dispatch()->onConnection('database');
        report(new RuntimeException('Stock sync skipped 3 items'));
    }
}
