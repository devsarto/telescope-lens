<?php

require_once __DIR__ . '/WorkerHarness.php';

use DevSarto\TelescopeLens\Tests\Fixtures\Jobs\ChildJob;
use DevSarto\TelescopeLens\Tests\Fixtures\Jobs\FailingJob;
use DevSarto\TelescopeLens\Tests\Fixtures\Jobs\ParentJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\Telescope;

/*
 * Explore lists one row per batch. A worker's batch holds no entry for the job that ran in it
 * (Telescope stores a job's entry where it was queued), so without help its row is whatever
 * else it holds, or nothing when it holds only queries. Real workers, real Telescope storage.
 */

beforeEach(function () {
    bootRealQueue($this->app);
    Route::get('/checkout', function () {
        ParentJob::dispatch()->onConnection('database');

        return 'ok';
    });

    $this->get('/checkout');
    Telescope::startRecording(false);
    FailingJob::dispatch()->onConnection('database');
    Telescope::store(app(EntriesRepository::class));

    workUntilEmpty();
});

afterEach(fn () => tearDownRealQueue());

/** @return list<string> one "type:Name" per row, "#n@batch" on a job's run */
function exploreRows(string $query): array
{
    return collect(test()->getJson("/telescope-lens/entries?{$query}")->assertOk()->json('entries'))
        ->map(fn (array $row) => $row['type'] . ':' . class_basename($row['content']['name'] ?? $row['content']['class'] ?? $row['content']['uri'] ?? '')
            . (isset($row['run_batch_id']) ? " #{$row['run_attempt']}@" . $row['run_batch_id'] : ''))
        ->all();
}

it('lists each run of a queued job as that job, opening its own batch', function () {
    $run = fn (string $class) => storedJob($class)->content['updated_batch_id'];

    expect(exploreRows('index_only=1'))->toBe([
        'job:ChildJob #1@' . $run(ChildJob::class),       // a run of queries only
        'job:FailingJob #1@' . $run(FailingJob::class),   // not its exception
        'job:ParentJob #1@' . $run(ParentJob::class),     // not the job it queued
        'job:FailingJob',                                  // where it was queued
        'request:checkout',
    ]);

    $rows = test()->getJson('/telescope-lens/entries?index_only=1')->json('entries');
    // The run's own batch. How many queries the worker makes to end a job differs by Laravel version and database.
    $stored = storedEntries()->where('batch_id', $run(FailingJob::class))->countBy('type')->all();
    expect($stored)->toHaveKeys(['exception', 'query'])
        ->and($rows[1]['batch_stats'])->toEqual($stored)
        ->and($rows[1]['batch_id'])->toBe(storedJob(FailingJob::class)->batch_id);
});

it('finds a job\'s run by the job\'s name, as its batch\'s text starts with it', function () {
    expect(exploreRows('q=ChildJob'))->toBe([
        'job:ChildJob #1@' . storedJob(ChildJob::class)->content['updated_batch_id'],
        // The batch that queued it, which mentions it: ParentJob's run.
        'job:ParentJob #1@' . storedJob(ParentJob::class)->content['updated_batch_id'],
    ]);
});

it('lists a released attempt as the job, not as the exception that ended it', function () {
    // An exception's trace names the job that threw: the row stands for its batch all the same.
    expect(exploreRows('q=Card+processor'))->toContain('job:FailingJob #1@' . storedJob(FailingJob::class)->content['updated_batch_id']);
});

it('keeps listing a run whose tagged entry Telescope took off the index', function () {
    // Telescope takes an exception off the index when the same one is recorded again. When the
    // run's tagged entry is that exception (a job that throws before anything else), the run
    // must not vanish from the list with it.
    $run    = storedJob(FailingJob::class)->content['updated_batch_id'];
    $tagged = DB::connection('testing')->table('telescope_entries_tags')
        ->join('telescope_entries', 'telescope_entries.uuid', '=', 'telescope_entries_tags.entry_uuid')
        ->where('telescope_entries.batch_id', $run)->where('telescope_entries_tags.tag', 'like', 'lens:job:%')
        ->value('telescope_entries.uuid');
    DB::connection('testing')->table('telescope_entries')->where('batch_id', $run)->update(['should_display_on_index' => 0]);

    expect($tagged)->not->toBeNull()
        // The entry that names the job and attempt also says, in one exact tag, that it is a run.
        ->and(tagsOf($tagged))->toContain('lens:job-run')
        ->and(exploreRows('index_only=1'))->toContain('job:FailingJob #1@' . $run);
});

it('finds the runs of a page by one exact tag, not by a tag prefix', function () {
    DB::connection('testing')->flushQueryLog();
    DB::connection('testing')->enableQueryLog();
    $this->getJson('/telescope-lens/entries?index_only=1')->assertOk();
    DB::connection('testing')->disableQueryLog();

    // The listing and its paging cursor: a `like 'lens:job:%'` there is a scan of every tag, on every page.
    $listing = collect(DB::connection('testing')->getQueryLog())
        ->filter(fn ($query) => str_contains($query['query'], 'exists') && str_contains($query['query'], 'telescope_entries_tags'));

    expect($listing)->not->toBeEmpty()
        ->and($listing->pluck('query')->implode(' '))->not->toContain(' like ')
        ->and($listing->flatMap(fn ($query) => $query['bindings'])->all())->toContain('lens:job-run')
        // Asked per entry, by the tags' primary key: without the offset PostgreSQL first collects
        // every run entry there is (measured: 73 ms a page with 200,000 runs, against 0.3 ms).
        ->and($listing->every(fn ($query) => (bool) preg_match('/tag["`]? = \? limit 1 offset 0\)/', $query['query'])))->toBeTrue();
});
