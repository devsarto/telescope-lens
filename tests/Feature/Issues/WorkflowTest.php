<?php

use DevSarto\TelescopeLens\Services\Issues\Capture\EventBuilder;
use DevSarto\TelescopeLens\Services\Issues\IssueRecorder;
use DevSarto\TelescopeLens\Services\Issues\IssueWorkflow;
use DevSarto\TelescopeLens\Services\ReleaseResolver;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Phase 5: what people do with issues.
 */

beforeEach(fn () => Bus::fake());

function workflowEvent(string $message = 'boom', array $overrides = []): array
{
    return $overrides + app(EventBuilder::class)->fromThrowable(new RuntimeException($message));
}

function release(string $version): void
{
    config()->set('telescope-lens.release', $version);
    app(ReleaseResolver::class)->flush();
}

it('assigns, comments and keeps a history', function () {
    $issue = lensIssue();

    $this->postJson("/telescope-lens/issues/{$issue->id}/assign", ['assignee' => 'jane@example.com'])
        ->assertOk()->assertJsonPath('assignee', 'jane@example.com');
    $this->postJson("/telescope-lens/issues/{$issue->id}/comments", ['body' => 'Happens only for tenant acme.'])
        ->assertStatus(201)->assertJsonPath('action', 'comment');
    $this->postJson("/telescope-lens/issues/{$issue->id}/comments", ['body' => '  '])->assertStatus(422);
    $this->postJson("/telescope-lens/issues/{$issue->id}/status", ['status' => 'resolved'])->assertOk();
    $this->postJson("/telescope-lens/issues/{$issue->id}/assign", ['assignee' => null])->assertOk()->assertJsonPath('assignee', null);

    $detail = $this->getJson("/telescope-lens/issues/{$issue->id}")->assertOk()->json();
    expect(array_column($detail['activity'], 'action'))->toBe(['unassigned', 'resolved', 'comment', 'assigned']);
    expect($detail['activity'][2]['body'])->toBe('Happens only for tenant acme.');

    expect($this->getJson('/telescope-lens/issues?status=resolved&assignee=none')->json('total'))->toBe(1);
    expect($this->getJson('/telescope-lens/issues?status=resolved&assignee=jane@example.com')->json('total'))->toBe(0);
});

it('wakes a snoozed issue after the agreed number of occurrences', function () {
    $recorder = app(IssueRecorder::class);
    $event    = fn () => workflowEvent('snoozed', ['id' => (string) Str::uuid(), 'fingerprint' => sha1('snoozed')]);
    $recorder->recordEvent($event());
    $id = (int) lensIssues()->value('id');

    $this->postJson("/telescope-lens/issues/{$id}/snooze", [])->assertStatus(422);
    $this->postJson("/telescope-lens/issues/{$id}/snooze", ['occurrences' => 3])
        ->assertOk()->assertJsonPath('status', 'ignored')->assertJsonPath('snoozed.occurrences', 4);

    $recorder->recordEvent($event());
    $recorder->recordEvent($event());
    expect(lensIssues()->value('status'))->toBe('ignored');

    $recorder->recordEvent($event());
    expect(lensIssues()->value('status'))->toBe('unresolved');
    expect(lensIssues()->value('snooze_until_count'))->toBeNull();

    $actions = DB::connection('testing')->table('telescope_lens_issue_activity')->where('issue_id', $id)->pluck('action')->all();
    expect($actions)->toContain('snoozed', 'unsnoozed');
});

it('counts the users condition of a snooze from now, like occurrences', function () {
    $recorder = app(IssueRecorder::class);
    $event    = fn (string $user) => workflowEvent('by-users', ['id' => (string) Str::uuid(), 'fingerprint' => sha1('by-users'), 'user_key' => $user]);
    foreach (['ann', 'bob', 'cy'] as $user) {
        $recorder->recordEvent($event($user));
    }
    $id = (int) lensIssues()->value('id');

    // 2 more users than the 3 already affected: wakes at 5, not on the next occurrence.
    $this->postJson("/telescope-lens/issues/{$id}/snooze", ['users' => 2])->assertOk()->assertJsonPath('snoozed.users', 5);

    $recorder->recordEvent($event('dee'));
    $recorder->recordEvent($event('ann'));
    expect(lensIssues()->value('status'))->toBe('ignored');

    $recorder->recordEvent($event('eve'));
    expect(lensIssues()->value('status'))->toBe('unresolved');
});

it('wakes a snoozed issue when its date passes, with or without a new occurrence', function () {
    $issue = lensIssue();
    app(IssueWorkflow::class)->snooze($issue->id, ['until' => now()->addDay()->toDateTimeString()]);

    expect(app(IssueWorkflow::class)->wakeExpiredSnoozes())->toBe(0);
    $this->travel(2)->days();
    expect(app(IssueWorkflow::class)->wakeExpiredSnoozes())->toBe(1);
    expect(lensIssues()->value('status'))->toBe('unresolved');
});

it('reopens an issue resolved in the next release only when a different release hits it', function () {
    $recorder = app(IssueRecorder::class);
    release('v1');
    $recorder->recordEvent(workflowEvent('rel', ['fingerprint' => sha1('rel')]));
    $id = (int) lensIssues()->value('id');

    $this->postJson("/telescope-lens/issues/{$id}/status", ['status' => 'resolved', 'in_next_release' => true])
        ->assertOk()->assertJsonPath('resolve_in_next_release', true);

    $recorder->recordEvent(workflowEvent('rel', ['fingerprint' => sha1('rel')]));                    // still v1: expected
    expect(lensIssues()->value('status'))->toBe('resolved');
    expect((int) lensIssues()->value('occurrences'))->toBe(2);

    release('v2');
    $recorder->recordEvent(workflowEvent('rel', ['fingerprint' => sha1('rel')]));                    // the fix did not work
    expect(lensIssues()->value('status'))->toBe('unresolved');
    expect((int) lensIssues()->value('regressions'))->toBe(1);
});

it('keeps an issue under the release it came back in, whichever releases see it afterwards', function () {
    $recorder = app(IssueRecorder::class);
    $event    = fn () => workflowEvent('rel', ['fingerprint' => sha1('rel')]);
    $cameBack = fn (string $version) => collect($this->getJson('/telescope-lens/releases/issues?' . http_build_query(['version' => $version, 'environment' => 'testing']))->json('regressed'))->pluck('id')->all();
    release('v1');
    $recorder->recordEvent($event());
    $id = (int) lensIssues()->value('id');
    $this->postJson("/telescope-lens/issues/{$id}/status", ['status' => 'resolved'])->assertOk();

    release('v2');
    $recorder->recordEvent($event());   // comes back in v2
    release('v3');
    $recorder->recordEvent($event());   // still open, seen again in v3

    expect(lensIssues()->first())->toMatchArray(['regressed_in_release' => 'v2', 'last_release' => 'v3'])
        ->and($cameBack('v2'))->toBe([$id])
        ->and($cameBack('v3'))->toBe([]);
});

it('reopens an issue all the same when the column for its release is not migrated yet', function () {
    $recorder = app(IssueRecorder::class);
    release('v1');
    $recorder->recordEvent(workflowEvent('rel', ['fingerprint' => sha1('rel')]));
    $id = (int) lensIssues()->value('id');
    $this->postJson("/telescope-lens/issues/{$id}/status", ['status' => 'resolved'])->assertOk();
    Illuminate\Support\Facades\Schema::connection('testing')->table('telescope_lens_issues', fn ($table) => $table->dropColumn('regressed_in_release'));

    release('v2');
    $recorder->recordEvent(workflowEvent('rel', ['fingerprint' => sha1('rel')]));

    expect(lensIssues()->first())->toMatchArray(['status' => 'unresolved', 'regressions' => 1])
        ->and($this->getJson('/telescope-lens/releases/issues?version=v2&environment=testing')->assertOk()->json('regressed'))->toBe([]);
});

it('merges duplicates and counts later occurrences on the merged issue', function () {
    $recorder = app(IssueRecorder::class);
    $a = workflowEvent('first shape', ['fingerprint' => sha1('a'), 'user_key' => 'u1', 'tags' => ['tenant' => 'acme']]);
    $b = workflowEvent('second shape', ['fingerprint' => sha1('b'), 'user_key' => 'u2', 'tags' => ['tenant' => 'acme']]);
    $recorder->recordEvent($a);
    $recorder->recordEvent(['id' => 'b1'] + $b);
    $recorder->recordEvent(['id' => 'b2', 'user_key' => 'u1'] + $b);
    [$target, $source] = lensIssues()->orderBy('id')->pluck('id')->all();

    $this->postJson("/telescope-lens/issues/{$target}/merge", ['ids' => [$source, 99999]])
        ->assertOk()->assertJsonPath('merged', 1)->assertJsonPath('occurrences', 3)->assertJsonPath('users_affected', 2);

    expect(lensIssues()->count())->toBe(1);
    expect((int) DB::connection('testing')->table('telescope_lens_issue_tags')->where('tag_key', 'tenant')->value('times'))->toBe(3);
    expect(DB::connection('testing')->table('telescope_lens_issue_events')->where('issue_id', $target)->count())->toBe(3);

    $recorder->recordEvent(['id' => 'b3'] + $b);                     // the merged shape happens again
    expect(lensIssues()->count())->toBe(1);
    expect((int) lensIssues()->value('occurrences'))->toBe(4);

    $detail = $this->getJson("/telescope-lens/issues/{$target}")->json();
    expect($detail['merged'][0]['fingerprint'])->toBe(sha1('b'));
    expect($detail['tags']['tenant'][0])->toMatchArray(['value' => 'acme', 'share' => 100]);

    $this->postJson("/telescope-lens/issues/{$target}/unmerge", ['fingerprint' => sha1('b')])->assertOk();
    $recorder->recordEvent(['id' => 'b4'] + $b);
    expect(lensIssues()->count())->toBe(2);
});

it('lets some people look and only others change', function () {
    $issue = lensIssue();
    config()->set('telescope-lens.authorization.manage_gate', 'manageTelescopeLens');
    Gate::define('manageTelescopeLens', fn ($user = null) => false);

    $this->getJson('/telescope-lens/issues')->assertOk();
    $this->postJson("/telescope-lens/issues/{$issue->id}/status", ['status' => 'resolved'])->assertStatus(403);
    $this->postJson('/telescope-lens/issues/bulk', ['ids' => [$issue->id], 'action' => 'delete'])->assertStatus(403);
    $this->deleteJson("/telescope-lens/issues/{$issue->id}")->assertStatus(403);
    $this->postJson("/telescope-lens/issues/{$issue->id}/analyse")->assertStatus(403);       // paid AI calls too
    $this->postJson('/telescope-lens/batches/some-batch/ai-explain')->assertStatus(403);
    expect(lensIssues()->value('status'))->toBe('unresolved');

    Gate::define('manageTelescopeLens', fn ($user = null) => true);
    $this->postJson("/telescope-lens/issues/{$issue->id}/status", ['status' => 'resolved'])->assertOk();
});

it('links stack frames to the repository at the release commit', function () {
    config()->set('telescope-lens.source.repository_url', 'https://github.com/acme/shop/');
    $issue = lensIssue(['last_release' => 'a1b2c3d']);

    expect($this->getJson("/telescope-lens/issues/{$issue->id}")->json('repository'))
        ->toBe(['template' => 'https://github.com/acme/shop/blob/{ref}/{file}#L{line}', 'ref' => 'a1b2c3d']);

    config()->set('telescope-lens.source.repository_url', 'https://gitlab.com/acme/shop');
    lensIssues()->update(['last_release' => 'v2.4.0']);
    expect($this->getJson("/telescope-lens/issues/{$issue->id}")->json('repository'))
        ->toBe(['template' => 'https://gitlab.com/acme/shop/-/blob/{ref}/{file}#L{line}', 'ref' => 'main']);
});

it('filters by level, type, handled and tag', function () {
    $recorder = app(IssueRecorder::class);
    $recorder->recordEvent(workflowEvent('one', ['fingerprint' => sha1('1'), 'tags' => ['tenant' => 'acme'], 'handled' => false]));
    $recorder->recordEvent(workflowEvent('two', ['fingerprint' => sha1('2'), 'tags' => ['tenant' => 'globex'], 'handled' => true]));
    $recorder->recordEvent(workflowEvent('three', ['fingerprint' => sha1('3'), 'type' => 'log', 'level' => 'critical', 'class' => 'log.critical']));

    $total = fn (string $query) => $this->getJson('/telescope-lens/issues?' . $query)->assertOk()->json('total');

    expect($total('tag=tenant:acme'))->toBe(1);
    expect($total('tag=tenant:nobody'))->toBe(0);
    expect($total('handled=no'))->toBe(1);
    expect($total('type=log'))->toBe(1);
    expect($total('level=critical'))->toBe(1);
    expect($total(''))->toBe(3);
});

it('tracks releases, what they introduced and when they were deployed', function () {
    $recorder = app(IssueRecorder::class);
    release('v1');
    $recorder->recordEvent(workflowEvent('old', ['fingerprint' => sha1('old')]));
    release('v2');
    $recorder->recordEvent(workflowEvent('old', ['fingerprint' => sha1('old')]));
    $recorder->recordEvent(workflowEvent('new in v2', ['fingerprint' => sha1('new')]));

    $this->artisan('telescope-lens:release', ['version' => 'v2'])->assertSuccessful();

    $releases = collect($this->getJson('/telescope-lens/releases')->assertOk()->json('releases'))->keyBy('version');
    expect($releases['v1'])->toMatchArray(['new_issues' => 1, 'open_issues' => 0, 'deployed_at' => null]);
    expect($releases['v2'])->toMatchArray(['new_issues' => 1, 'open_issues' => 2]);
    expect($releases['v2']['deployed_at'])->not->toBeNull();
});

it('counts what each filter choice would leave, and sums up the last day', function () {
    lensIssue(['level' => 'fatal', 'type' => 'fatal', 'environment' => 'production', 'first_seen_at' => now()->toDateTimeString()]);
    lensIssue(['level' => 'error', 'type' => 'exception', 'environment' => 'production', 'assignee' => 'maya@acme.test']);
    lensIssue(['level' => 'error', 'type' => 'exception', 'environment' => 'staging']);
    lensIssue(['level' => 'warning', 'type' => 'performance', 'environment' => 'production', 'status' => 'resolved']);

    $facets = $this->getJson('/telescope-lens/issues?status=unresolved&level=error')->json('facets');
    // The level counts ignore the level filter itself; the others respect it.
    expect($facets['level'])->toBe(['error' => 2, 'fatal' => 1])
        ->and($facets['environment'])->toEqualCanonicalizing(['production' => 1, 'staging' => 1])
        ->and($facets['assignee'])->toEqualCanonicalizing(['none' => 1, 'maya@acme.test' => 1])
        ->and($facets['type'])->toBe(['exception' => 2]);

    $overview = $this->getJson('/telescope-lens/issues/overview?environment=production')->assertOk()->json();
    expect($overview['unresolved'])->toBe(2)
        ->and($overview['by_level'])->toEqualCanonicalizing(['fatal' => 1, 'error' => 1])
        ->and($overview['new_24h'])->toBe(3);
});

it('sums up the same issues the list shows, under every filter it has', function () {
    lensIssue(['level' => 'error', 'type' => 'exception', 'message' => 'Card declined', 'assignee' => 'maya@acme.test']);
    lensIssue(['level' => 'error', 'type' => 'exception', 'message' => 'Card declined']);
    lensIssue(['level' => 'warning', 'type' => 'exception', 'message' => 'Card declined']);
    lensIssue(['level' => 'error', 'type' => 'log', 'message' => 'Stock sync failed']);
    lensIssue(['level' => 'error', 'type' => 'exception', 'message' => 'Card declined', 'status' => 'ignored']);

    foreach (['type=exception', 'q=declined', 'assignee=none', 'type=exception&level=error'] as $query) {
        $list     = $this->getJson("/telescope-lens/issues?status=unresolved&{$query}")->assertOk()->json();
        $overview = $this->getJson("/telescope-lens/issues/overview?{$query}")->assertOk()->json();

        expect($overview['unresolved'])->toBe($list['counts']['unresolved'], $query)
            // The level breakdown ignores the level filter, like the filter menus do.
            ->and($overview['by_level'])->toEqualCanonicalizing($list['facets']['level'], $query);
    }

    expect($this->getJson('/telescope-lens/issues/overview?type=exception&level=error')->json('by_level'))
        ->toEqualCanonicalizing(['error' => 2, 'warning' => 1]);
});
