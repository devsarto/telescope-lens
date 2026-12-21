<?php

/*
 * A real queue for the worker tests: Telescope's own service provider and watchers, the
 * `database` queue driver on the test connection, and `queue:work --once` run in-process,
 * so every Telescope and queue event fires exactly as it does in a deployed worker.
 */

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\Queue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Telescope\Telescope;
use Laravel\Telescope\TelescopeServiceProvider;
use Laravel\Telescope\Watchers;

function bootRealQueue(\Illuminate\Foundation\Application $app): void
{
    config([
        'queue.connections.database' => [
            'driver' => 'database', 'connection' => 'testing', 'table' => 'jobs',
            'queue' => 'default', 'retry_after' => 90, 'after_commit' => false,
        ],
        'queue.failed' => ['driver' => 'database-uuids', 'database' => 'testing', 'table' => 'failed_jobs'],
        'telescope.enabled' => true,
        'telescope.storage.database.connection' => 'testing',
        'telescope.watchers' => [
            Watchers\JobWatcher::class       => true,
            Watchers\BatchWatcher::class     => true,
            Watchers\ExceptionWatcher::class => true,
            Watchers\RequestWatcher::class   => ['enabled' => true, 'size_limit' => 64],
            Watchers\QueryWatcher::class     => ['enabled' => true, 'slow' => 1000],
            Watchers\ClientRequestWatcher::class => true,
        ],
    ]);

    $schema = Schema::connection('testing');
    $schema->dropIfExists('jobs');
    $schema->dropIfExists('failed_jobs');
    $schema->create('jobs', function (Blueprint $table) {
        $table->id();
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
    $schema->create('failed_jobs', function (Blueprint $table) {
        $table->id();
        $table->string('uuid')->unique();
        $table->text('connection');
        $table->text('queue');
        $table->longText('payload');
        $table->longText('exception');
        $table->timestamp('failed_at')->useCurrent();
    });

    $app->register(TelescopeServiceProvider::class);
    Telescope::$entriesQueue = [];
    Telescope::$updatesQueue = [];
    Telescope::startRecording(false);
}

/** Telescope's watchers and payload hooks are static: drop this test's before the next test boots. */
function tearDownRealQueue(): void
{
    Queue::createPayloadUsing(null);
    Telescope::$entriesQueue = [];
    Telescope::$updatesQueue = [];
    Telescope::$filterUsing  = [];
    Telescope::stopRecording();
}

/** One `queue:work --once` run: picks up and runs at most one job. */
function workOnce(): void
{
    Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--timeout' => 0]);
}

/** A worker that loops, as `queue:work` and Horizon do, until no job is due. */
function workUntilEmpty(): void
{
    // A test process holds far more than a worker's default 128 MB, which would stop it after one job.
    Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0, '--timeout' => 0, '--memory' => 4096]);
}

/** @return \Illuminate\Support\Collection<int, object> stored Telescope entries, content decoded */
function storedEntries(?string $type = null): \Illuminate\Support\Collection
{
    return DB::connection('testing')->table('telescope_entries')
        ->when($type, fn ($q) => $q->where('type', $type))
        ->orderBy('sequence')->get()
        ->map(function ($row) {
            $row->content = json_decode($row->content, true);

            return $row;
        });
}

function storedJob(string $class): ?object
{
    return storedEntries('job')->first(fn ($job) => ($job->content['name'] ?? null) === $class);
}

/** The batches tagged as the job's runs, by attempt (any of its first `$upTo`). @return array<int, string> */
function taggedRuns(string $jobUuid, int $upTo = 20): array
{
    return app(\DevSarto\TelescopeLens\Services\Tracing\JobCorrelation::class)->runsOf($jobUuid, range(1, $upTo));
}

/** @return list<string> */
function tagsOf(string $uuid): array
{
    return DB::connection('testing')->table('telescope_entries_tags')->where('entry_uuid', $uuid)->pluck('tag')->all();
}
