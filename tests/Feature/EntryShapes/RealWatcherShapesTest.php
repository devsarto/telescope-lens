<?php

use DevSarto\TelescopeLens\Mcp\EntryText;
use DevSarto\TelescopeLens\Tests\Fixtures\Listeners\OrderPlaced;
use DevSarto\TelescopeLens\Tests\Fixtures\Listeners\SendReceipt;
use DevSarto\TelescopeLens\Traits\GeneratesSearchText;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\Telescope;
use Laravel\Telescope\TelescopeServiceProvider;
use Laravel\Telescope\Watchers;

/*
 * Lens reads keys out of Telescope's entries for search text, MCP summaries and the UI. The
 * fixtures are written by hand, so a wrong shape there passes every test while real entries
 * break (jobs were "UnknownJob", mail lost its recipients, an event threw). Here each entry is
 * recorded by Telescope's own watcher and Lens reads what was really stored.
 */

beforeEach(function () {
    config([
        'mail.default'      => 'array',
        'telescope.enabled' => true,
        'telescope.watchers' => [
            Watchers\CacheWatcher::class         => true,
            Watchers\EventWatcher::class         => ['enabled' => true, 'ignore' => []],
            Watchers\GateWatcher::class          => true,
            Watchers\LogWatcher::class           => ['enabled' => true, 'level' => 'debug'],
            Watchers\MailWatcher::class          => true,
            Watchers\ClientRequestWatcher::class => true,
        ],
    ]);
    $this->app->register(TelescopeServiceProvider::class);
    Telescope::$entriesQueue = [];
    Telescope::startRecording(false);
});

afterEach(function () {
    Telescope::$entriesQueue = [];
    Telescope::stopRecording();
});

/** The one entry of this type Telescope stored, as a row. */
function recorded(string $type): object
{
    Telescope::store(app(EntriesRepository::class));

    return DB::connection('testing')->table('telescope_entries')->where('type', $type)->sole();
}

function searchText(object $entry): string
{
    return (new class {
        use GeneratesSearchText;

        public function text(object $entry): string
        {
            return $this->generateSearchText($entry);
        }
    })->text($entry);
}

function mcpSummary(object $entry): string
{
    return EntryText::summary(['type' => $entry->type, 'content' => $entry->content]);
}

it('indexes a mail by its recipients, which Telescope stores as address => name', function () {
    Mail::raw('Thanks', fn ($m) => $m->to('buyer@example.com', 'Buyer')->subject('Your order shipped'));

    $mail = recorded('mail');

    expect(json_decode($mail->content, true)['to'])->toBe(['buyer@example.com' => 'Buyer'])
        ->and(searchText($mail))->toContain('buyer@example.com')->toContain('Your order shipped')
        ->and(mcpSummary($mail))->toBe('To: buyer@example.com  Subject: Your order shipped');
});

it('indexes an event by its listeners, which Telescope stores as {name, queued}', function () {
    Event::listen(OrderPlaced::class, [SendReceipt::class, 'handle']);
    event(new OrderPlaced(42));

    $event = recorded('event');

    expect(json_decode($event->content, true)['listeners'])->toBe([['name' => SendReceipt::class . '@handle', 'queued' => false]])
        ->and(searchText($event))->toContain('Order Placed')->toContain('Send Receipt');
});

it('indexes the other entry types from what their watchers store', function (string $type, Closure $record, array $expected) {
    $record();

    $entry = recorded($type);
    $text  = searchText($entry);

    foreach ($expected as $part) {
        expect($text)->toContain($part);
    }
})->with([
    'cache'          => ['cache', fn () => Cache::put('cart:42', 'x', 60), ['set', 'cart:42']],
    'gate'           => ['gate', function () {
        Gate::define('refund-order', fn ($user = null) => false);
        Gate::allows('refund-order');
    }, ['refund-order', 'denied']],
    'log'            => ['log', fn () => Log::warning('Stock low', ['sku' => 'A1']), ['level=warning', 'Stock low', 'A1']],
    'client_request' => ['client_request', function () {
        Http::fake(['*' => Http::response(['ok' => true], 201)]);
        Http::get('https://rates.example.com/v1/usd');
    }, ['GET', 'https://rates.example.com/v1/usd', 'status=201']],
]);
