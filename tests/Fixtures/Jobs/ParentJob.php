<?php

namespace DevSarto\TelescopeLens\Tests\Fixtures\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/** Runs a query, then queues a child job: request → job → child, across workers. */
class ParentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function handle(): void
    {
        DB::connection('testing')->select("select 'parent work'");
        ChildJob::dispatch()->onConnection('database');
    }
}
