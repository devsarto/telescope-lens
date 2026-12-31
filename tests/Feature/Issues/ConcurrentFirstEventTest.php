<?php

use DevSarto\TelescopeLens\Services\Issues\IssueRecorder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/*
 * Two processes see a new error for the first time at the same moment. On MySQL the second one's
 * transaction reads from a snapshot taken before the first one's issue existed. Needs a second
 * connection to the same database, so it runs on a real server only (LENS_TEST_DB=mysql|pgsql).
 */

it('counts an event whose issue another process opened a moment earlier', function () {
    config(['database.connections.other' => config('database.connections.testing')]);

    $event = ['id' => 'second', 'class' => 'App\\Exceptions\\Race', 'message' => 'x', 'fingerprint' => sha1('race'),
        'environment' => 'testing', 'occurred_at' => now()->toDateTimeString()];

    // The other process opens the issue right after this one looked for it and found none.
    $raced = false;
    DB::listen(function (QueryExecuted $query) use (&$raced) {
        if ($raced || $query->connectionName !== 'testing' || ! str_starts_with($query->sql, 'select')
            || ! str_contains($query->sql, 'telescope_lens_issues') || ! str_contains($query->sql, 'fingerprint')) {
            return;
        }
        $raced = true;
        DB::connection('other')->table('telescope_lens_issues')->insert([
            'fingerprint' => sha1('race'), 'environment' => 'testing', 'exception_class' => 'App\\Exceptions\\Race', 'message' => 'x',
            'occurrences' => 1, 'first_seen_at' => now(), 'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    });

    expect(app(IssueRecorder::class)->recordEvent($event, alert: false, dedupe: true))->toBeTrue();

    expect($raced)->toBeTrue()
        ->and((int) lensIssues()->where('fingerprint', sha1('race'))->value('occurrences'))->toBe(2)
        ->and(DB::connection('testing')->table('telescope_lens_seen_events')->where('event_id', 'second')->count())->toBe(1);
    DB::disconnect('other');
})->skip(fn () => in_array(strtolower((string) getenv('LENS_TEST_DB')), ['', 'sqlite'], true), 'needs a database server');
