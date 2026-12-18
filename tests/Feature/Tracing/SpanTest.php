<?php

use DevSarto\TelescopeLens\Mcp\EntryText;
use DevSarto\TelescopeLens\Span;
use DevSarto\TelescopeLens\TelescopeLens;
use Illuminate\Support\Facades\DB;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\Storage\DatabaseEntriesRepository;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;

beforeEach(function () {
    // The test app does not register Telescope's own provider: give it its storage.
    $this->app->instance(EntriesRepository::class, new DatabaseEntriesRepository('testing', 1000));
    Telescope::$entriesQueue = [];
    Telescope::startRecording();
});

afterEach(function () {
    Telescope::$entriesQueue = [];
    Telescope::$filterUsing  = [];
    Telescope::stopRecording();
});

function queryEntry(string $sql): IncomingEntry
{
    $entry = IncomingEntry::make(['sql' => $sql, 'time' => 1.5]);
    Telescope::recordQuery($entry);

    return $entry;
}

/** @return list<string> types and names, in queue order */
function queued(): array
{
    return array_map(fn (IncomingEntry $e) => $e->type === 'span' ? 'span:' . $e->content['name'] : $e->type . ':' . ($e->content['sql'] ?? ''), Telescope::$entriesQueue);
}

it('times the callback, returns its value, and lists what ran inside', function () {
    $before = queryEntry('select before');

    $result = TelescopeLens::span('pricing.calculate', function (Span $span) {
        queryEntry('select prices');
        queryEntry('select taxes');
        usleep(15_000);
        $span->attribute('lines', 3);

        return 42;
    }, ['cart' => 7]);

    $span = collect(Telescope::$entriesQueue)->firstWhere('type', 'span');

    expect($result)->toBe(42)
        // Queued where it began, so the timeline reads it before what ran inside it.
        ->and(queued())->toBe(['query:select before', 'span:pricing.calculate', 'query:select prices', 'query:select taxes'])
        ->and($span->content['duration'])->toBeGreaterThanOrEqual(15)
        ->and($span->content['status'])->toBe('ok')
        ->and($span->content['attributes'])->toBe(['cart' => 7, 'lines' => 3])
        ->and($span->content['children'])->toBe([Telescope::$entriesQueue[2]->uuid, Telescope::$entriesQueue[3]->uuid])
        ->and($span->content['children'])->not->toContain($before->uuid)
        ->and($span->content)->not->toHaveKey('exception');
});

it('nests spans: the outer one lists the inner one and everything in it', function () {
    TelescopeLens::span('checkout', function () {
        queryEntry('select cart');
        TelescopeLens::span('stripe.charge', fn () => queryEntry('insert payment'));
    });

    $spans = collect(Telescope::$entriesQueue)->where('type', 'span')->keyBy(fn ($e) => $e->content['name']);

    expect(queued())->toBe(['span:checkout', 'query:select cart', 'span:stripe.charge', 'query:insert payment'])
        ->and($spans['checkout']->content['children'])->toHaveCount(3)
        ->and($spans['checkout']->content['children'])->toContain($spans['stripe.charge']->uuid)
        ->and($spans['stripe.charge']->content['children'])->toBe([Telescope::$entriesQueue[3]->uuid]);
});

it('marks the span failed and rethrows what the callback threw', function () {
    $thrown = null;
    try {
        TelescopeLens::span('stripe.charge', function () {
            queryEntry('insert payment');
            throw new DomainException('Card declined');
        });
    } catch (DomainException $e) {
        $thrown = $e;
    }

    $span = collect(Telescope::$entriesQueue)->firstWhere('type', 'span');

    expect($thrown?->getMessage())->toBe('Card declined')
        ->and($span->content['status'])->toBe('error')
        ->and($span->content['exception'])->toBe(DomainException::class)
        ->and($span->content['children'])->toHaveCount(1);
});

it('just runs the code when Telescope is not recording', function () {
    Telescope::stopRecording();

    $result = TelescopeLens::span('quiet', fn () => 'ran');
    $span = TelescopeLens::startSpan('manual');
    $span->finish();

    expect($result)->toBe('ran')
        ->and(Telescope::$entriesQueue)->toBe([])
        ->and($span->isFinished())->toBeTrue();
});

it('records a started span once, when it is finished, and never one left open', function () {
    $span = TelescopeLens::startSpan('import', ['file' => 'orders.csv']);
    queryEntry('insert order');
    $span->attribute('rows', 1)->finish();
    $span->finish();

    TelescopeLens::startSpan('forgotten');

    $spans = collect(Telescope::$entriesQueue)->where('type', 'span');
    expect($spans)->toHaveCount(1)
        ->and($spans->first()->content['attributes'])->toBe(['file' => 'orders.csv', 'rows' => 1]);
});

it('goes through the application\'s Telescope filters like any entry', function () {
    Telescope::filter(fn (IncomingEntry $entry) => $entry->type !== 'span');

    TelescopeLens::span('filtered', fn () => queryEntry('select kept'));

    expect(queued())->toBe(['query:select kept']);
});

it('copes with the queue being stored while the span ran', function () {
    queryEntry('select one');
    queryEntry('select two');
    $span = TelescopeLens::startSpan('long.command');
    Telescope::$entriesQueue = [];                       // Telescope stored the batch
    $after = queryEntry('select three');
    $span->finish();

    $recorded = collect(Telescope::$entriesQueue)->firstWhere('type', 'span');
    expect(queued())->toBe(['span:long.command', 'query:select three'])
        ->and($recorded->content['children'])->toBe([$after->uuid]);
});

it('never breaks the application when recording fails', function () {
    Telescope::filter(fn () => throw new RuntimeException('a broken Telescope filter'));

    expect(TelescopeLens::span('safe', fn () => 'still ran'))->toBe('still ran');
});

it('shows spans nested in the request timeline', function () {
    Telescope::recordRequest(IncomingEntry::make(['method' => 'POST', 'uri' => '/checkout', 'response_status' => 200, 'duration' => 120]));
    TelescopeLens::span('checkout', function () {
        queryEntry('select cart');
        TelescopeLens::span('stripe.charge', fn () => queryEntry('insert payment'));
    });
    queryEntry('select after');
    Telescope::store(app(EntriesRepository::class));

    $batchId = DB::connection('testing')->table('telescope_entries')->value('batch_id');
    $rows = collect($this->getJson('/telescope-lens/sequence?batch_id=' . $batchId)->assertOk()->json('entries'));
    $row = fn (string $text) => $rows->first(fn ($e) => ($e['content']['name'] ?? $e['content']['sql'] ?? '') === $text);

    expect($row('checkout')['depth'])->toBe(0)
        ->and($row('select cart')['depth'])->toBe(1)
        ->and($row('select cart')['span_uuid'])->toBe($row('checkout')['uuid'])
        ->and($row('stripe.charge')['depth'])->toBe(1)
        ->and($row('insert payment')['depth'])->toBe(2)
        ->and($row('insert payment')['span_uuid'])->toBe($row('stripe.charge')['uuid'])
        ->and($row('select after')['depth'])->toBe(0)
        ->and($row('select after')['span_uuid'])->toBeNull()
        ->and($row('stripe.charge')['duration_own_ms'])->toBeFloat();
});

it('describes a span for AI assistants', function () {
    $text = EntryText::summary(['type' => 'span', 'content' => ['name' => 'stripe.charge', 'duration' => 412.5, 'status' => 'error', 'exception' => 'App\\Exceptions\\CardDeclined', 'children' => ['a', 'b']]]);

    expect($text)->toBe('span stripe.charge  (412.5ms, failed: App\\Exceptions\\CardDeclined, 2 inside)');
});

it('places a span at the time it began, not when it ended', function () {
    $began = now()->startOfSecond();
    Carbon\Carbon::setTestNow($began);
    $span = TelescopeLens::startSpan('slow.report');
    Carbon\Carbon::setTestNow($began->copy()->addSeconds(3));
    $query = queryEntry('select totals');
    $span->finish();
    Carbon\Carbon::setTestNow();

    $recorded = collect(Telescope::$entriesQueue)->firstWhere('type', 'span');
    expect($recorded->recordedAt->toDateTimeString())->toBe($began->toDateTimeString())
        ->and($query->recordedAt->toDateTimeString())->toBe($began->copy()->addSeconds(3)->toDateTimeString());
});

it('nests an exception reported inside a span where it happened, though Telescope stores exceptions first', function () {
    Telescope::recordRequest(IncomingEntry::make(['method' => 'POST', 'uri' => '/checkout', 'response_status' => 200, 'duration' => 80]));
    TelescopeLens::span('stripe.charge', function () {
        queryEntry('insert attempt');
        $e = new RuntimeException('Card declined');
        Telescope::recordException(new Laravel\Telescope\IncomingExceptionEntry($e, [
            'class' => RuntimeException::class, 'file' => __FILE__, 'line' => __LINE__, 'message' => 'Card declined', 'trace' => [], 'line_preview' => [],
        ]));
        queryEntry('update attempt');
    });
    queryEntry('select after');
    Telescope::store(app(EntriesRepository::class));

    $batchId = DB::connection('testing')->table('telescope_entries')->value('batch_id');
    $rows = collect($this->getJson('/telescope-lens/sequence?batch_id=' . $batchId)->assertOk()->json('entries'));
    $label = fn ($e) => $e['type'] === 'exception' ? 'exception' : ($e['content']['name'] ?? $e['content']['sql'] ?? $e['type']);

    // Stored first, shown where it ran: inside the span, between its two queries.
    expect($rows->map($label)->reject(fn ($l) => $l === 'request')->values()->all())
        ->toBe(['stripe.charge', 'insert attempt', 'exception', 'update attempt', 'select after'])
        ->and($rows->firstWhere('type', 'exception')['depth'])->toBe(1)
        ->and($rows->firstWhere('type', 'exception')['span_uuid'])->toBe($rows->firstWhere('type', 'span')['uuid']);
});

it('places exceptions first in a span and inside nested spans where they ran', function () {
    $exception = fn (string $message) => Telescope::recordException(new Laravel\Telescope\IncomingExceptionEntry(new RuntimeException($message), [
        'class' => RuntimeException::class, 'file' => __FILE__, 'line' => __LINE__, 'message' => $message, 'trace' => [], 'line_preview' => [],
    ]));

    Telescope::recordRequest(IncomingEntry::make(['method' => 'GET', 'uri' => '/report', 'response_status' => 200, 'duration' => 50]));
    TelescopeLens::span('outer', function () use ($exception) {
        $exception('first thing in outer');
        queryEntry('select a');
        TelescopeLens::span('inner', function () use ($exception) {
            queryEntry('select b');
            $exception('last thing in inner');
        });
    });
    Telescope::store(app(EntriesRepository::class));

    $batchId = DB::connection('testing')->table('telescope_entries')->where('type', 'request')->value('batch_id');
    $rows = collect($this->getJson('/telescope-lens/sequence?batch_id=' . $batchId)->assertOk()->json('entries'))
        ->reject(fn ($e) => $e['type'] === 'request')->values();
    $label = fn ($e) => $e['content']['name'] ?? $e['content']['sql'] ?? $e['content']['message'];

    expect($rows->map(fn ($e) => $label($e) . '@' . $e['depth'])->all())->toBe([
        'outer@0', 'first thing in outer@1', 'select a@1', 'inner@1', 'select b@2', 'last thing in inner@2',
    ]);
});
