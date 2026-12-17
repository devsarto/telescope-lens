<?php

use DevSarto\TelescopeLens\Services\Issues\IssueRecorder;
use DevSarto\TelescopeLens\TelescopeLens;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

/**
 * Phase 2 of the review plan (the B-numbers are the plan's).
 */

// ─── B4 ──────────────────────────────────────────────────────────────────────

it('only counts occurrences past the per-minute detail rate', function () {
    Bus::fake();
    config()->set('telescope-lens.issues.detail_per_minute', 3);
    $recorder = app(IssueRecorder::class);

    foreach (range(1, 10) as $i) {
        $recorder->record([lensException(['message' => "storm {$i}", 'user' => ['id' => $i]])]);
    }

    $issue = lensIssues()->first();
    expect((int) $issue->occurrences)->toBe(10);                       // every one is counted
    expect($issue->message)->toBe('storm 4');                          // first + 3 detailed repeats
    expect(DB::connection('testing')->table('telescope_lens_issue_events')->count())->toBe(4);
    expect((int) DB::connection('testing')->table('telescope_lens_issue_stats')->sum('count'))->toBe(10);
});

it('records every occurrence in full when the detail rate is switched off', function () {
    Bus::fake();
    config()->set('telescope-lens.issues.detail_per_minute', 0);

    foreach (range(1, 8) as $i) {
        app(IssueRecorder::class)->record([lensException()]);
    }

    expect(DB::connection('testing')->table('telescope_lens_issue_events')->count())->toBe(8);
});

it('still reopens a resolved issue during a storm', function () {
    Bus::fake();
    config()->set('telescope-lens.issues.detail_per_minute', 1);
    $recorder = app(IssueRecorder::class);

    foreach (range(1, 5) as $i) {
        $recorder->record([lensException()]);
    }
    lensIssues()->update(['status' => 'resolved']);

    $recorder->record([lensException()]);

    expect(lensIssues()->value('status'))->toBe('unresolved');
    expect((int) lensIssues()->value('regressions'))->toBe(1);
});

// ─── B5 ──────────────────────────────────────────────────────────────────────

it('schedules the daily issue prune, and not when it is switched off', function () {
    $commands = fn () => collect(app(Schedule::class)->events())->map->command->implode(' | ');

    expect($commands())->toContain('telescope-lens:issues:prune');

    config()->set('telescope-lens.issues.retention.schedule', false);
    app()->forgetInstance(Schedule::class);

    expect($commands())->not->toContain('telescope-lens:issues:prune');
});

// ─── B6 + B8 ─────────────────────────────────────────────────────────────────

it('lists the environments that have issues and filters by one', function () {
    lensIssue(['environment' => 'production']);
    lensIssue(['environment' => 'production']);
    lensIssue(['environment' => 'staging']);

    $all = $this->getJson('/telescope-lens/issues')->assertOk()->json();
    expect($all['environments'])->toBe(['production', 'staging']);
    expect($all['total'])->toBe(3);

    $staging = $this->getJson('/telescope-lens/issues?environment=staging')->assertOk()->json();
    expect($staging['total'])->toBe(1);
    expect($staging['counts']['unresolved'])->toBe(1);
});

it('resolves, ignores and deletes several issues at once', function () {
    [$a, $b, $c] = [lensIssue(), lensIssue(), lensIssue()];

    $this->postJson('/telescope-lens/issues/bulk', ['ids' => [$a->id, $b->id, 999999], 'action' => 'resolved'])
        ->assertOk()
        ->assertJson(['affected' => 2, 'counts' => ['unresolved' => 1, 'resolved' => 2]]);

    $this->postJson('/telescope-lens/issues/bulk', ['ids' => [$c->id], 'action' => 'ignored'])
        ->assertOk()->assertJson(['affected' => 1]);

    DB::connection('testing')->table('telescope_lens_issue_events')->insert([
        'issue_id' => $a->id, 'entry_uuid' => 'u-1', 'occurred_at' => now()->toDateTimeString(),
    ]);

    $this->postJson('/telescope-lens/issues/bulk', ['ids' => [$a->id, $b->id], 'action' => 'delete'])
        ->assertOk()->assertJson(['affected' => 2]);

    expect(lensIssues()->pluck('id')->all())->toBe([(int) $c->id]);
    expect(DB::connection('testing')->table('telescope_lens_issue_events')->count())->toBe(0);
});

it('rejects an unknown bulk action and deletes a single issue', function () {
    $issue = lensIssue();

    $this->postJson('/telescope-lens/issues/bulk', ['ids' => [$issue->id], 'action' => 'explode'])->assertStatus(422);
    $this->deleteJson("/telescope-lens/issues/{$issue->id}")->assertOk()->assertJson(['deleted' => true]);
    $this->deleteJson("/telescope-lens/issues/{$issue->id}")->assertNotFound();
});

// ─── A16 / B3 ────────────────────────────────────────────────────────────────

it('knows the dashboard is off in production until it is switched on', function () {
    expect(TelescopeLens::dashboardEnabled())->toBeTrue();           // testing

    app()->detectEnvironment(fn () => 'production');
    expect(TelescopeLens::dashboardEnabled())->toBeFalse();

    config()->set('telescope-lens.route.production_enabled', true);
    expect(TelescopeLens::dashboardEnabled())->toBeTrue();

    config()->set('telescope-lens.route.enabled', false);
    expect(TelescopeLens::dashboardEnabled())->toBeFalse();

    app()->detectEnvironment(fn () => 'testing');
});

// ─── Found by running the suite on PostgreSQL ────────────────────────────────

it('finds entries by a class name, whose backslashes are an escape character in LIKE', function () {
    DevSarto\TelescopeLens\Tests\Fixtures\TelescopeEntryFactory::new()->type('exception')
        ->content(['class' => 'App\\Exceptions\\PaymentFailed', 'message' => 'Card 100% declined', 'file' => 'app/a.php', 'line' => 1])->create();
    DevSarto\TelescopeLens\Tests\Fixtures\TelescopeEntryFactory::new()->type('exception')
        ->content(['class' => 'App\\Exceptions\\Other', 'message' => 'Card 100x declined', 'file' => 'app/b.php', 'line' => 1])->create();

    $search = fn (string $q) => app(DevSarto\TelescopeLens\Services\EntryQueryService::class)->fallbackSearch($q);

    expect($search('App\\Exceptions\\PaymentFailed'))->toHaveCount(1);
    expect($search('paymentfailed'))->toHaveCount(1);          // case does not matter
    expect($search('100% declined'))->toHaveCount(1);          // % is taken literally
});

it('does not run alert rules for occurrences past the detail rate, and still catches the spike', function () {
    Bus::fake();
    config()->set('telescope-lens.issues.detail_per_minute', 3);
    config()->set('telescope-lens.alerts.slack.webhook_url', 'https://hooks.slack.test/x');
    config()->set('telescope-lens.alerts.rules', [
        ['name' => 'busy', 'when' => 'spike', 'threshold' => 8],
        ['name' => 'very busy', 'when' => 'spike', 'threshold' => 9],
    ]);
    $this->travelTo(now()->setTime(10, 0, 5));
    $recorder = app(IssueRecorder::class);

    foreach (range(1, 4) as $i) {
        $recorder->record([lensException()]);
    }

    DB::connection('testing')->enableQueryLog();
    foreach (range(5, 10) as $i) {
        $recorder->record([lensException()]);                 // past the rate: counted only
    }
    $read = collect(DB::connection('testing')->getQueryLog())
        ->filter(fn ($q) => str_starts_with(strtolower($q['query']), 'select') && str_contains($q['query'], 'telescope_lens_issue_stats'));
    expect($read)->toBeEmpty();
    Bus::assertNotDispatched(\DevSarto\TelescopeLens\Jobs\SendIssueAlertJob::class);

    // The next minute's first occurrence reaches the rules, and asks for the hour's count once.
    $this->travel(1)->minute();
    DB::connection('testing')->flushQueryLog();
    $recorder->record([lensException()]);
    $read = collect(DB::connection('testing')->getQueryLog())
        ->filter(fn ($q) => str_starts_with(strtolower($q['query']), 'select') && str_contains($q['query'], 'telescope_lens_issue_stats'));
    expect($read)->toHaveCount(1);
    Bus::assertDispatchedTimes(\DevSarto\TelescopeLens\Jobs\SendIssueAlertJob::class, 2);
});
