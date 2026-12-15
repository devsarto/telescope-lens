<?php

use DevSarto\TelescopeLens\Services\Issues\IssueRecorder;
use DevSarto\TelescopeLens\Services\LLMAdapter;
use DevSarto\TelescopeLens\Tests\Fixtures\TelescopeEntryFactory;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

beforeEach(fn () => Bus::fake());

// ─── List ────────────────────────────────────────────────────────────────────

it('lists unresolved issues by default, newest first, with status counts', function () {
    $old      = lensIssue(['exception_class' => 'App\\Exceptions\\Old', 'last_seen_at' => now()->subHours(5)->toDateTimeString()]);
    $recent   = lensIssue(['exception_class' => 'App\\Exceptions\\Recent', 'last_seen_at' => now()->subMinute()->toDateTimeString()]);
    lensIssue(['status' => 'resolved']);
    lensIssue(['status' => 'ignored']);
    lensIssue(['status' => 'ignored']);

    $response = $this->getJson('/telescope-lens/issues');

    $response->assertOk();
    expect($response->json('total'))->toBe(2);
    expect(array_column($response->json('issues'), 'id'))->toBe([(int) $recent->id, (int) $old->id]);
    expect($response->json('counts'))->toBe(['unresolved' => 2, 'resolved' => 1, 'ignored' => 2]);
    expect($response->json('issues.0.short_class'))->toBe('Recent');
    expect($response->json('issues.0.trend'))->toHaveCount(24);
    expect($response->json('has_more'))->toBeFalse();
});

it('filters by status, searches and sorts', function () {
    lensIssue(['exception_class' => 'App\\Exceptions\\PaymentFailed', 'occurrences' => 5]);
    lensIssue(['exception_class' => 'Illuminate\\Database\\QueryException', 'message' => 'SQLSTATE[23000] duplicate', 'occurrences' => 900]);
    lensIssue(['status' => 'resolved', 'exception_class' => 'App\\Exceptions\\Fixed']);

    expect($this->getJson('/telescope-lens/issues?status=resolved')->json('issues.0.short_class'))->toBe('Fixed');
    expect($this->getJson('/telescope-lens/issues?status=all')->json('total'))->toBe(3);
    expect($this->getJson('/telescope-lens/issues?q=SQLSTATE')->json('issues.0.short_class'))->toBe('QueryException');
    expect($this->getJson('/telescope-lens/issues?q=nothing-matches')->json('total'))->toBe(0);
    expect($this->getJson('/telescope-lens/issues?sort=occurrences')->json('issues.0.occurrences'))->toBe(900);
});

it('treats search wildcards literally', function () {
    lensIssue(['message' => '100% of requests failed']);
    lensIssue(['message' => 'something else']);

    expect($this->getJson('/telescope-lens/issues?q=' . urlencode('100%'))->json('total'))->toBe(1);
    expect($this->getJson('/telescope-lens/issues?q=' . urlencode('%'))->json('total'))->toBe(1);
});

it('paginates', function () {
    foreach (range(1, 7) as $i) {
        lensIssue(['last_seen_at' => now()->subMinutes($i)->toDateTimeString()]);
    }

    $first  = $this->getJson('/telescope-lens/issues?per_page=3');
    $second = $this->getJson('/telescope-lens/issues?per_page=3&page=3');

    expect($first->json('issues'))->toHaveCount(3);
    expect($first->json('has_more'))->toBeTrue();
    expect($second->json('issues'))->toHaveCount(1);
    expect($second->json('has_more'))->toBeFalse();
});

it('includes the last 24 hours as an hourly trend', function () {
    $issue = lensIssue();
    DB::connection('testing')->table('telescope_lens_issue_stats')->insert([
        ['issue_id' => $issue->id, 'bucket' => now()->startOfHour()->toDateTimeString(), 'count' => 4],
        ['issue_id' => $issue->id, 'bucket' => now()->startOfHour()->subHours(2)->toDateTimeString(), 'count' => 9],
        ['issue_id' => $issue->id, 'bucket' => now()->startOfHour()->subHours(40)->toDateTimeString(), 'count' => 100],
    ]);

    $trend = $this->getJson('/telescope-lens/issues')->json('issues.0.trend');

    expect($trend[23])->toBe(4);
    expect($trend[21])->toBe(9);
    expect(array_sum($trend))->toBe(13);
});

// ─── Detail ──────────────────────────────────────────────────────────────────

it('shows an issue with its snapshot, trends and recent occurrences', function () {
    $batch   = 'batch-detail-1';
    $request = lensEntry('request', ['method' => 'POST', 'uri' => '/checkout', 'user' => ['id' => 7]], $batch);
    $error   = lensException([], $batch);

    // Only the first occurrence still exists in Telescope; the second was pruned.
    TelescopeEntryFactory::new()->type('exception')->uuid($error->uuid)->batchId($batch)->create();
    app(IssueRecorder::class)->record([$request, $error]);
    app(IssueRecorder::class)->record([lensException()]);

    $id       = lensIssues()->value('id');
    $response = $this->getJson("/telescope-lens/issues/{$id}");

    $response->assertOk();
    expect($response->json('occurrences'))->toBe(2);
    expect($response->json('sample.frames'))->toHaveCount(3);
    expect($response->json('hourly'))->toHaveCount(24);
    expect($response->json('daily'))->toHaveCount(14);
    expect(array_sum(array_column($response->json('daily'), 'count')))->toBe(2);

    $events = $response->json('events');
    expect($events)->toHaveCount(2);
    expect($events[0]['in_telescope'])->toBeFalse();   // newest first: the pruned one
    expect($events[1]['in_telescope'])->toBeTrue();
    expect($events[1]['batch_id'])->toBe($batch);
    expect($response->json('first_seen_at'))->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/');
});

it('returns 404 for an unknown issue', function () {
    $this->getJson('/telescope-lens/issues/999')->assertStatus(404);
    $this->postJson('/telescope-lens/issues/999/status', ['status' => 'resolved'])->assertStatus(404);
    $this->postJson('/telescope-lens/issues/999/analyse')->assertStatus(404);
});

// ─── Lifecycle ───────────────────────────────────────────────────────────────

it('resolves, reopens and ignores an issue', function () {
    config()->set('telescope-lens.release', 'v9.9.9');
    $issue = lensIssue();

    $resolved = $this->postJson("/telescope-lens/issues/{$issue->id}/status", ['status' => 'resolved']);
    $resolved->assertOk();
    expect($resolved->json('status'))->toBe('resolved');
    expect($resolved->json('resolved_at'))->not->toBeNull();
    expect($resolved->json('resolved_by'))->toBe('dashboard');
    expect($resolved->json('resolved_in_release'))->toBe('v9.9.9');

    $reopened = $this->postJson("/telescope-lens/issues/{$issue->id}/status", ['status' => 'unresolved']);
    expect($reopened->json('status'))->toBe('unresolved');
    expect($reopened->json('resolved_at'))->toBeNull();

    $ignored = $this->postJson("/telescope-lens/issues/{$issue->id}/status", ['status' => 'ignored']);
    expect($ignored->json('status'))->toBe('ignored');
});

it('rejects an unknown status', function () {
    $issue = lensIssue();

    $this->postJson("/telescope-lens/issues/{$issue->id}/status", ['status' => 'deleted'])->assertStatus(422);
    $this->postJson("/telescope-lens/issues/{$issue->id}/status", [])->assertStatus(422);
    expect(lensIssues()->value('status'))->toBe('unresolved');
});

it('flags a resolved issue as a regression when it happens again', function () {
    app(IssueRecorder::class)->record([lensException()]);
    $id = lensIssues()->value('id');
    $this->postJson("/telescope-lens/issues/{$id}/status", ['status' => 'resolved'])->assertOk();

    app(IssueRecorder::class)->record([lensException()]);

    $issue = $this->getJson("/telescope-lens/issues/{$id}");
    expect($issue->json('status'))->toBe('unresolved');
    expect($issue->json('is_regression'))->toBeTrue();
    expect($issue->json('regressions'))->toBe(1);
});

// ─── Authorization ───────────────────────────────────────────────────────────

it('enforces the gate on read and write routes outside local and testing', function () {
    $this->app->detectEnvironment(fn () => 'staging');
    config()->set('telescope-lens.authorization.allowed_emails', ['lead@example.com']);
    $issue = lensIssue();

    // Guest
    $this->getJson('/telescope-lens/issues')->assertStatus(403);
    $this->postJson("/telescope-lens/issues/{$issue->id}/status", ['status' => 'resolved'])->assertStatus(403);
    expect(lensIssues()->value('status'))->toBe('unresolved');

    // Signed in, but not on the list
    $stranger = (new User())->forceFill(['id' => 1, 'email' => 'someone@example.com']);
    $this->actingAs($stranger)
        ->postJson("/telescope-lens/issues/{$issue->id}/status", ['status' => 'resolved'])
        ->assertStatus(403);
    expect(lensIssues()->value('status'))->toBe('unresolved');

    // Allowed
    $lead = (new User())->forceFill(['id' => 2, 'email' => 'lead@example.com']);
    $this->actingAs($lead)
        ->postJson("/telescope-lens/issues/{$issue->id}/status", ['status' => 'resolved'])
        ->assertOk();

    $row = lensIssues()->first();
    expect($row->status)->toBe('resolved');
    expect($row->resolved_by)->toBe('lead@example.com');
});

// ─── AI analysis ─────────────────────────────────────────────────────────────

function recordedIssueId(array $exception = []): int
{
    app(IssueRecorder::class)->record([
        lensEntry('request', ['method' => 'POST', 'uri' => '/checkout?email=ada@example.com'], 'b1'),
        lensException($exception + ['line_preview' => [144 => '$gateway = $this->client;', 145 => 'throw new RuntimeException("timeout");']], 'b1'),
    ]);

    return (int) lensIssues()->value('id');
}

it('says why analysis is unavailable when no LLM is configured', function () {
    config()->set('telescope-lens.llm.driver', 'none');

    $response = $this->postJson('/telescope-lens/issues/' . recordedIssueId() . '/analyse');

    $response->assertOk();
    expect($response->json('available'))->toBeFalse();
    expect($response->json('reason'))->toContain('No LLM driver configured');
});

it('never calls the LLM when analysis is disabled by the privacy switch', function () {
    config()->set('telescope-lens.llm.driver', 'openai');
    config()->set('telescope-lens.llm.openai.api_key', 'test-key');
    config()->set('telescope-lens.privacy.llm_analysis', false);

    $mock = Mockery::mock(LLMAdapter::class);
    $mock->shouldNotReceive('chat');
    app()->instance(LLMAdapter::class, $mock);

    $response = $this->postJson('/telescope-lens/issues/' . recordedIssueId() . '/analyse');

    expect($response->json('available'))->toBeFalse();
    expect($response->json('reason'))->toContain('disabled by configuration');
});

it('analyses an issue once, stores the result and redacts what it sends', function () {
    config()->set('telescope-lens.llm.driver', 'openai');
    config()->set('telescope-lens.llm.openai.api_key', 'test-key');

    $sent = null;
    $mock = Mockery::mock(LLMAdapter::class);
    $mock->shouldReceive('chat')->once()->withArgs(function (string $system, string $user) use (&$sent) {
        $sent = $user;

        return str_contains($system, '**Root cause**');
    })->andReturn("**Root cause**\nThe gateway client times out.\n\n**Fix**\nAdd a retry.");
    app()->instance(LLMAdapter::class, $mock);

    $id = recordedIssueId(['message' => 'Charge failed for ada@example.com with token=sk_live_abcdefghijklmnop1234']);

    $first = $this->postJson("/telescope-lens/issues/{$id}/analyse");
    $first->assertOk();
    expect($first->json('available'))->toBeTrue();
    expect($first->json('cached'))->toBeFalse();
    expect($first->json('analysis'))->toContain('gateway client times out');

    // What left the building
    $digest = json_decode($sent, true);
    expect($digest['exception']['class'])->toBe('RuntimeException');
    expect($digest['while'])->toBe('POST /checkout?email=[email]');
    expect($digest['source'][0]['lines'])->toHaveKey('145');
    expect($sent)->not->toContain('ada@example.com');
    expect($sent)->not->toContain('sk_live_abcdefghijklmnop1234');

    // Second call is served from the stored analysis (the mock allows chat only once).
    $second = $this->postJson("/telescope-lens/issues/{$id}/analyse");
    expect($second->json('cached'))->toBeTrue();
    expect($this->getJson("/telescope-lens/issues/{$id}")->json('ai_analysis'))->toContain('Add a retry');
});

it('leaves source out of the digest when send_source is off', function () {
    config()->set('telescope-lens.llm.driver', 'openai');
    config()->set('telescope-lens.llm.openai.api_key', 'test-key');
    config()->set('telescope-lens.privacy.send_source', false);

    $sent = null;
    $mock = Mockery::mock(LLMAdapter::class);
    $mock->shouldReceive('chat')->once()->withArgs(function ($system, $user) use (&$sent) {
        $sent = $user;

        return true;
    })->andReturn('**Root cause** unknown');
    app()->instance(LLMAdapter::class, $mock);

    $this->postJson('/telescope-lens/issues/' . recordedIssueId() . '/analyse')->assertOk();

    expect(json_decode($sent, true))->not->toHaveKey('source');
    expect($sent)->not->toContain('throw new RuntimeException');
});

it('reports a provider failure without a 5xx and without storing anything', function () {
    config()->set('telescope-lens.llm.driver', 'openai');
    config()->set('telescope-lens.llm.openai.api_key', 'test-key');

    $mock = Mockery::mock(LLMAdapter::class);
    $mock->shouldReceive('chat')->once()->andThrow(new RuntimeException('upstream 503'));
    app()->instance(LLMAdapter::class, $mock);

    $id       = recordedIssueId();
    $response = $this->postJson("/telescope-lens/issues/{$id}/analyse");

    $response->assertOk();
    expect($response->json('available'))->toBeFalse();
    expect(lensIssues()->value('ai_analysis'))->toBeNull();
});

it('explains what to do when the issue tables have not been migrated', function () {
    Illuminate\Support\Facades\Schema::connection('testing')->drop('telescope_lens_issues');

    $response = $this->getJson('/telescope-lens/issues');

    $response->assertStatus(503);
    expect($response->json('error'))->toContain('php artisan migrate');
});
