<?php

use DevSarto\TelescopeLens\Tests\Fixtures\TelescopeEntryFactory;

beforeEach(function () {
    // TestCase::setUp() already calls setUpDatabase(); nothing extra needed.
});

it('returns recent entries ordered by sequence descending', function () {
    // Arrange — use request (primary type, visible in default view)
    $first  = TelescopeEntryFactory::new()->type('request')->create();
    $second = TelescopeEntryFactory::new()->type('request')->create();
    $third  = TelescopeEntryFactory::new()->type('request')->create();

    // Act
    $response = $this->getJson('/telescope-lens/entries');

    // Assert
    $response->assertStatus(200);
    $uuids = collect($response->json('entries'))->pluck('uuid')->values()->toArray();
    expect($uuids)->toBe([$third->uuid, $second->uuid, $first->uuid]);
});

it('filters entries by type', function () {
    // Arrange
    $logEntry     = TelescopeEntryFactory::new()->type('log')->create();
    $requestEntry = TelescopeEntryFactory::new()->type('request')->create();

    // Act
    $response = $this->getJson('/telescope-lens/entries?type=log');

    // Assert
    $response->assertStatus(200);
    $uuids = collect($response->json('entries'))->pluck('uuid')->toArray();
    expect($uuids)->toContain($logEntry->uuid)
        ->not->toContain($requestEntry->uuid);
});

it('filters entries by batch_id', function () {
    // Arrange
    $batchId    = 'batch-same-001';
    $entryOne   = TelescopeEntryFactory::new()->type('request')->batchId($batchId)->create();
    $entryTwo   = TelescopeEntryFactory::new()->type('log')->batchId($batchId)->create();
    $otherEntry = TelescopeEntryFactory::new()->type('query')->create();

    // Act
    $response = $this->getJson('/telescope-lens/entries?batch_id=' . $batchId);

    // Assert
    $response->assertStatus(200);
    $uuids = collect($response->json('entries'))->pluck('uuid')->toArray();
    expect($uuids)->toContain($entryOne->uuid)
        ->toContain($entryTwo->uuid)
        ->not->toContain($otherEntry->uuid);
});

it('filters entries by family_hash', function () {
    // Arrange
    $hash        = 'family-hash-abc';
    $familyEntry = TelescopeEntryFactory::new()->type('request')->familyHash($hash)->create();
    $otherEntry  = TelescopeEntryFactory::new()->type('request')->familyHash('different-hash')->create();

    // Act
    $response = $this->getJson('/telescope-lens/entries?family_hash=' . $hash);

    // Assert
    $response->assertStatus(200);
    $uuids = collect($response->json('entries'))->pluck('uuid')->toArray();
    expect($uuids)->toContain($familyEntry->uuid)
        ->not->toContain($otherEntry->uuid);
});

it('filters entries by date_range from date_from and date_to', function () {
    // Arrange — use request (primary type)
    $old    = TelescopeEntryFactory::new()->type('request')->createdAt('2024-01-01 10:00:00')->create();
    $inRange = TelescopeEntryFactory::new()->type('request')->createdAt('2024-06-15 12:00:00')->create();
    $recent  = TelescopeEntryFactory::new()->type('request')->createdAt('2024-12-31 23:00:00')->create();

    // Act
    $response = $this->getJson('/telescope-lens/entries?date_from=2024-06-01&date_to=2024-06-30');

    // Assert
    $response->assertStatus(200);
    $uuids = collect($response->json('entries'))->pluck('uuid')->toArray();
    expect($uuids)->toContain($inRange->uuid)
        ->not->toContain($old->uuid)
        ->not->toContain($recent->uuid);
});

it('filters entries by time_range shorthand e.g. 1h', function () {
    // Arrange — use request (primary type)
    $recent = TelescopeEntryFactory::new()
        ->type('request')
        ->createdAt(now()->subMinutes(30)->toDateTimeString())
        ->create();

    $old = TelescopeEntryFactory::new()
        ->type('request')
        ->createdAt(now()->subHours(3)->toDateTimeString())
        ->create();

    // Act
    $response = $this->getJson('/telescope-lens/entries?time_range=1h');

    // Assert
    $response->assertStatus(200);
    $uuids = collect($response->json('entries'))->pluck('uuid')->toArray();
    expect($uuids)->toContain($recent->uuid)
        ->not->toContain($old->uuid);
});

it('filters entries by user_id via Auth tag', function () {
    // Arrange
    $userOneEntry = TelescopeEntryFactory::new()
        ->type('request')
        ->withUser(1, 'Alice', 'alice@example.com')
        ->create();

    $userTwoEntry = TelescopeEntryFactory::new()
        ->type('request')
        ->withUser(2, 'Bob', 'bob@example.com')
        ->create();

    // Act
    $response = $this->getJson('/telescope-lens/entries?user_id=1');

    // Assert
    $response->assertStatus(200);
    $uuids = collect($response->json('entries'))->pluck('uuid')->toArray();
    expect($uuids)->toContain($userOneEntry->uuid)
        ->not->toContain($userTwoEntry->uuid);
});

it('filters entries by tag', function () {
    // Arrange
    $tagged   = TelescopeEntryFactory::new()->type('model')->withTag('App\\Models\\User:1')->create();
    $untagged = TelescopeEntryFactory::new()->type('model')->create();

    // Act
    $response = $this->getJson('/telescope-lens/entries?tag=' . urlencode('App\\Models\\User:1'));

    // Assert
    $response->assertStatus(200);
    $uuids = collect($response->json('entries'))->pluck('uuid')->toArray();
    expect($uuids)->toContain($tagged->uuid)
        ->not->toContain($untagged->uuid);
});

it('respects limit parameter', function () {
    // Arrange — use request (primary type)
    foreach (range(1, 5) as $_) {
        TelescopeEntryFactory::new()->type('request')->create();
    }

    // Act
    $response = $this->getJson('/telescope-lens/entries?limit=2');

    // Assert
    $response->assertStatus(200);
    expect($response->json('entries'))->toHaveCount(2);
});

it('applies cursor pagination via before_sequence', function () {
    // Arrange — use request (primary type)
    $first  = TelescopeEntryFactory::new()->type('request')->create();
    $second = TelescopeEntryFactory::new()->type('request')->create();
    $third  = TelescopeEntryFactory::new()->type('request')->create();

    // Act — request entries before the third entry's sequence
    $response = $this->getJson('/telescope-lens/entries?before_sequence=' . $third->sequence);

    // Assert
    $response->assertStatus(200);
    $uuids = collect($response->json('entries'))->pluck('uuid')->toArray();
    expect($uuids)->toContain($first->uuid)
        ->toContain($second->uuid)
        ->not->toContain($third->uuid);
});

it('filters by index_only true', function () {
    // Arrange
    $indexable    = TelescopeEntryFactory::new()->type('request')->create();
    $nonIndexable = TelescopeEntryFactory::new()->type('request')->shouldNotDisplayOnIndex()->create();

    // Act
    $response = $this->getJson('/telescope-lens/entries?index_only=true');

    // Assert
    $response->assertStatus(200);
    $uuids = collect($response->json('entries'))->pluck('uuid')->toArray();
    expect($uuids)->toContain($indexable->uuid)
        ->not->toContain($nonIndexable->uuid);
});

it('shows all entries of a type individually when index_only and type filter are both set', function () {
    // Arrange — 4 job entries share the same batch_id (e.g. one request dispatched 4 jobs).
    // When filtering by type=job the user expects to see all 4 individually, not 1.
    $batchId = (string) \Illuminate\Support\Str::uuid();
    $jobs = [];
    for ($i = 0; $i < 4; $i++) {
        $jobs[] = TelescopeEntryFactory::new()->type('job')->batchId($batchId)->create();
    }

    // A request entry in the same batch should not appear in the job-filtered list
    TelescopeEntryFactory::new()->type('request')->batchId($batchId)->create();

    // Act
    $response = $this->getJson('/telescope-lens/entries?index_only=true&type=job');

    // Assert — all 4 jobs returned individually, not collapsed to 1
    $response->assertStatus(200);
    $uuids = collect($response->json('entries'))->pluck('uuid')->toArray();

    expect(count($uuids))->toBe(4);
    foreach ($jobs as $job) {
        expect($uuids)->toContain($job->uuid);
    }
});

it('lists every occurrence of a repeated exception, as the type counts do', function () {
    // Telescope keeps only the latest occurrence of an exception on its index: it clears
    // should_display_on_index on the earlier ones with the same family_hash.
    $older  = TelescopeEntryFactory::new()->type('exception')->familyHash('payment-timeout')->content(['class' => 'RuntimeException', 'message' => 'Payment gateway timeout'])->shouldNotDisplayOnIndex()->create();
    $latest = TelescopeEntryFactory::new()->type('exception')->familyHash('payment-timeout')->content(['class' => 'RuntimeException', 'message' => 'Payment gateway timeout'])->create();

    $count = collect($this->getJson('/telescope-lens/types')->json('types'))->firstWhere('type', 'exception')['count'];
    $listed = collect($this->getJson('/telescope-lens/entries?index_only=1&type=exception')->json('entries'))->pluck('uuid');
    $found  = collect($this->getJson('/telescope-lens/entries?index_only=1&q=gateway')->json('entries'))->pluck('uuid');

    expect($count)->toBe(2)
        ->and($listed->all())->toEqualCanonicalizing([$older->uuid, $latest->uuid])
        ->and($found->all())->toContain($older->uuid, $latest->uuid);
});

it('includes batch_stats when index_only is set', function () {
    // Arrange — one primary request + query/log siblings + exception
    $batchId = 'batch-stats-test-001';
    TelescopeEntryFactory::new()->type('request')->batchId($batchId)->create();
    TelescopeEntryFactory::new()->type('query')->batchId($batchId)->shouldNotDisplayOnIndex()->create();
    TelescopeEntryFactory::new()->type('query')->batchId($batchId)->shouldNotDisplayOnIndex()->create();
    TelescopeEntryFactory::new()->type('log')->batchId($batchId)->shouldNotDisplayOnIndex()->create();
    TelescopeEntryFactory::new()->type('exception')->batchId($batchId)->create();

    // Act
    $response = $this->getJson('/telescope-lens/entries?index_only=true&batch_id=' . $batchId);

    // Assert
    $response->assertStatus(200);
    $entry = collect($response->json('entries'))->first();
    // All types in the batch are counted — display filtering is the frontend's responsibility
    expect($entry)->toHaveKey('batch_stats')
        ->and($entry['batch_stats']['request'])->toBe(1)
        ->and($entry['batch_stats']['query'])->toBe(2)
        ->and($entry['batch_stats']['log'])->toBe(1)
        ->and($entry['batch_stats']['exception'])->toBe(1);
});

it('filters log entries by log_level param', function () {
    // Arrange
    $errorLog = TelescopeEntryFactory::new()->type('log')->content(['level' => 'error', 'message' => 'Something failed'])->create();
    $infoLog  = TelescopeEntryFactory::new()->type('log')->content(['level' => 'info',  'message' => 'All good'])->create();

    // Act
    $response = $this->getJson('/telescope-lens/entries?type=log&log_level=error');

    // Assert
    $response->assertStatus(200);
    $uuids = collect($response->json('entries'))->pluck('uuid')->toArray();
    expect($uuids)->toContain($errorLog->uuid)
        ->not->toContain($infoLog->uuid);
});

it('filters log entries by level param (alias for log_level)', function () {
    // Arrange
    $warnLog  = TelescopeEntryFactory::new()->type('log')->content(['level' => 'warning', 'message' => 'Watch out'])->create();
    $debugLog = TelescopeEntryFactory::new()->type('log')->content(['level' => 'debug',   'message' => 'Verbose'])->create();

    // Act
    $response = $this->getJson('/telescope-lens/entries?type=log&level=warning');

    // Assert
    $response->assertStatus(200);
    $uuids = collect($response->json('entries'))->pluck('uuid')->toArray();
    expect($uuids)->toContain($warnLog->uuid)
        ->not->toContain($debugLog->uuid);
});

it('filters job entries by status field', function () {
    $failed = TelescopeEntryFactory::new()
        ->type('job')
        ->content(['status' => 'failed', 'displayName' => 'App\\Jobs\\ProcessPayment'])
        ->create();
    $pending = TelescopeEntryFactory::new()
        ->type('job')
        ->content(['status' => 'pending', 'displayName' => 'App\\Jobs\\ProcessPayment'])
        ->create();

    $response = $this->getJson('/telescope-lens/entries?type=job&status=failed');

    $response->assertStatus(200);
    $uuids = collect($response->json('entries'))->pluck('uuid')->toArray();
    expect($uuids)->toContain($failed->uuid)
        ->not->toContain($pending->uuid);
});

// ─── Classic search (q param → fallbackSearch) ────────────────────────────

it('classic search matches entries by content keyword', function () {
    $matching   = TelescopeEntryFactory::new()->type('request')->content(['uri' => '/api/checkout', 'method' => 'POST'])->create();
    $unrelated  = TelescopeEntryFactory::new()->type('request')->content(['uri' => '/api/users', 'method' => 'GET'])->create();

    $response = $this->getJson('/telescope-lens/entries?q=checkout');

    $response->assertStatus(200);
    $uuids = collect($response->json('entries'))->pluck('uuid')->toArray();
    expect($uuids)->toContain($matching->uuid)
        ->not->toContain($unrelated->uuid);
});

it('classic search does not return entries just because their type matches the keyword', function () {
    // "notification" matches type='notification' but NOT this entry's content
    $byTypeOnly = TelescopeEntryFactory::new()->type('notification')->content(['subject' => 'Welcome', 'mailer' => 'smtp'])->create();
    // This one has the keyword in content
    $byContent  = TelescopeEntryFactory::new()->type('request')->content(['uri' => '/api/send-notification'])->create();

    $response = $this->getJson('/telescope-lens/entries?q=notification');

    $response->assertStatus(200);
    $uuids = collect($response->json('entries'))->pluck('uuid')->toArray();
    // Only the content match should appear; the type-name match must not
    expect($uuids)->toContain($byContent->uuid)
        ->not->toContain($byTypeOnly->uuid);
});

it('classic search excludes hidden entry types from results', function () {
    $hidden  = TelescopeEntryFactory::new()->type('gate')->content(['ability' => 'checksum-check', 'result' => true])->create();
    $visible = TelescopeEntryFactory::new()->type('request')->content(['uri' => '/api/checksum'])->create();

    $response = $this->getJson('/telescope-lens/entries?q=checksum');

    $response->assertStatus(200);
    $uuids = collect($response->json('entries'))->pluck('uuid')->toArray();
    expect($uuids)->toContain($visible->uuid)
        ->not->toContain($hidden->uuid);
});

it('uri_contains filter on sqlite scopes the LIKE to the uri JSON key (no false positives)', function () {
    // Match: uri actually contains "orders"
    $orders = TelescopeEntryFactory::new()
        ->type('request')
        ->content(['method' => 'GET', 'uri' => '/api/orders/42', 'response_status' => 200])
        ->create();

    // Decoy: another field happens to contain "orders" but the uri does not.
    // Old (broken) implementation matched anywhere in content → false positive.
    $decoy = TelescopeEntryFactory::new()
        ->type('exception')
        ->content([
            'class'   => 'RuntimeException',
            'message' => 'failed to read orders from queue',
            'uri'     => '/api/users',
        ])
        ->create();

    $response = $this->getJson('/telescope-lens/entries?uri_contains=orders');

    $response->assertStatus(200);
    $uuids = collect($response->json('entries'))->pluck('uuid')->all();
    expect($uuids)->toContain($orders->uuid)
        ->not->toContain($decoy->uuid);
});

it('sends entry times with the app timezone offset, so browsers elsewhere read them right', function () {
    // Telescope stores `Y-m-d H:i:s` in the app timezone. Without an offset a browser in
    // another zone read it as local time: requests a minute old showed as "2h ago".
    config(['app.timezone' => 'Africa/Cairo']);
    TelescopeEntryFactory::new()->type('request')->createdAt('2026-12-17 11:18:17')->create();

    $response = $this->getJson('/telescope-lens/entries');

    expect($response->json('entries.0.created_at'))->toBe('2026-12-17T11:18:17+02:00');
});

// ─── Explore filters and search: accuracy ─────────────────────────────────

it('filters by an HTTP status stored as a number', function () {
    // Telescope stores response_status as an integer; the filter arrives as text.
    $failed = TelescopeEntryFactory::new()->type('request')->content(['uri' => '/a', 'method' => 'GET', 'response_status' => 500])->create();
    $ok     = TelescopeEntryFactory::new()->type('request')->content(['uri' => '/b', 'method' => 'GET', 'response_status' => 200])->create();

    $uuids = collect($this->getJson('/telescope-lens/entries?index_only=1&status=500')->json('entries'))->pluck('uuid');

    expect($uuids->all())->toBe([$failed->uuid]);
});

it('filters by a user id that is not a number', function () {
    $mine   = TelescopeEntryFactory::new()->type('request')->withTag('Auth:01HV6ZK1T4')->create();
    $theirs = TelescopeEntryFactory::new()->type('request')->withTag('Auth:2')->create();

    $uuids = collect($this->getJson('/telescope-lens/entries?index_only=1&user_id=01HV6ZK1T4')->json('entries'))->pluck('uuid');

    expect($uuids->all())->toBe([$mine->uuid]);
});

it('says when a keyword search has more results, and pages through them without repeats', function () {
    $uuids = collect(range(1, 3))->map(fn ($i) => TelescopeEntryFactory::new()->type('request')
        ->content(['uri' => "/checkout/{$i}", 'method' => 'POST'])->createdAt('2026-12-17 11:00:00')->create()->uuid);

    $first = $this->getJson('/telescope-lens/entries?index_only=1&q=checkout&limit=2');
    expect($first->json('has_more'))->toBeTrue()->and($first->json('entries'))->toHaveCount(2);

    $last = collect($first->json('entries'))->last()['sequence'];
    $next = $this->getJson("/telescope-lens/entries?index_only=1&q=checkout&limit=2&before_sequence={$last}");

    expect($next->json('has_more'))->toBeFalse();
    $seen = collect($first->json('entries'))->merge($next->json('entries'))->pluck('uuid');
    expect($seen->sort()->values()->all())->toBe($uuids->sort()->values()->all());
});

it('keeps short codes such as a status or SKU in a keyword search', function () {
    $match = TelescopeEntryFactory::new()->type('request')->content(['uri' => '/checkout', 'method' => 'POST', 'response_status' => 500])->create();
    TelescopeEntryFactory::new()->type('request')->content(['uri' => '/checkout', 'method' => 'POST', 'response_status' => 201])->create();

    $uuids = collect($this->getJson('/telescope-lens/entries?index_only=1&q=checkout%20500')->json('entries'))->pluck('uuid');

    expect($uuids->all())->toBe([$match->uuid]);
});

it('does not list a job\'s run again on the next page when its tagged entry is off the index', function () {
    $jobUuid = (string) Illuminate\Support\Str::uuid();
    $queuedIn = (string) Illuminate\Support\Str::uuid();
    $ranIn    = (string) Illuminate\Support\Str::uuid();

    TelescopeEntryFactory::new()->type('request')->batchId($queuedIn)->create();
    TelescopeEntryFactory::new()->type('job')->uuid($jobUuid)->batchId($queuedIn)->content(['name' => 'App\\Jobs\\SendInvoice', 'status' => 'failed'])->create();
    $older = TelescopeEntryFactory::new()->type('request')->create();
    // The worker's batch: all it holds is an exception Telescope took off the index when it happened again.
    TelescopeEntryFactory::new()->type('exception')->batchId($ranIn)->shouldNotDisplayOnIndex()->withTag("lens:job:{$jobUuid}:1")->withTag('lens:job-run')->create();
    $newest = TelescopeEntryFactory::new()->type('request')->create();

    $first = $this->getJson('/telescope-lens/entries?index_only=1&limit=2')->assertOk()->json();
    $last  = end($first['entries']);
    $next  = $this->getJson('/telescope-lens/entries?index_only=1&limit=2&before_sequence=' . ($last['_batch_cursor'] ?? $last['sequence']))->assertOk()->json();

    $rows = fn (array $page) => array_map(fn ($entry) => $entry['run_batch_id'] ?? $entry['batch_id'], $page['entries']);

    expect($rows($first))->toBe([$newest->batch_id, $ranIn])
        ->and($first['has_more'])->toBeTrue()
        ->and($rows($next))->toBe([$older->batch_id, $queuedIn]);
});
