<?php

use DevSarto\TelescopeLens\Services\Performance\RouteTag;
use DevSarto\TelescopeLens\Tests\Fixtures\TelescopeEntryFactory;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;

/** A request Telescope holds for GET /orders/{order}, with its queries. */
function routeRequest(float $duration, int $status = 200, int $queries = 0, ?string $at = null, string $route = '/orders/{order}', string $method = 'GET'): object
{
    $batch = (string) Str::uuid();
    $entry = TelescopeEntryFactory::new()->type('request')->batchId($batch)
        ->content(['method' => $method, 'uri' => '/orders/' . random_int(1, 999) . '?token=secret', 'response_status' => $status, 'duration' => $duration, 'memory' => 12.5, 'user' => ['id' => 7]])
        ->withTag(RouteTag::for($method, $route))
        ->createdAt($at ?? now()->toDateTimeString())
        ->create();
    for ($i = 0; $i < $queries; $i++) {
        TelescopeEntryFactory::new()->type('query')->batchId($batch)->create();
    }

    return $entry;
}

function routeRequests(string $query = ''): array
{
    return test()->getJson('/telescope-lens/performance/requests?method=GET&route=' . urlencode('/orders/{order}') . $query)->assertOk()->json();
}

it('lists the slowest requests of a route first, with what each one did', function () {
    $fast = routeRequest(40, queries: 2);
    $slow = routeRequest(2400, queries: 31);
    $mid  = routeRequest(300);
    routeRequest(9000, route: '/orders');                    // another route
    routeRequest(9000, method: 'POST');                      // same pattern, other method

    $data = routeRequests();

    expect(array_column($data['requests'], 'uuid'))->toBe([$slow->uuid, $mid->uuid, $fast->uuid])
        ->and($data['requests'][0])->toMatchArray(['status' => 200, 'duration' => 2400.0, 'queries' => 31, 'memory_mb' => 12.5, 'user_id' => 7, 'batch_id' => $slow->batch_id])
        // The path only: query strings carry tokens.
        ->and($data['requests'][0]['uri'])->not->toContain('token')
        ->and($data['matched'])->toBe(3)
        ->and($data['scanned_all'])->toBeTrue();
});

it('lists the latest, or only the failed ones', function () {
    $old    = routeRequest(100, at: now()->subHours(2)->toDateTimeString());
    $failed = routeRequest(50, status: 503, at: now()->subHour()->toDateTimeString());
    $new    = routeRequest(10);

    expect(array_column(routeRequests('&order=recent')['requests'], 'uuid'))->toBe([$new->uuid, $failed->uuid, $old->uuid]);

    $errors = routeRequests('&order=errors');
    expect(array_column($errors['requests'], 'uuid'))->toBe([$failed->uuid])
        ->and($errors['matched'])->toBe(1)
        ->and($errors['order'])->toBe('errors');
});

it('keeps to the period asked for', function () {
    routeRequest(100, at: now()->subHours(30)->toDateTimeString());
    $recent = routeRequest(100, at: now()->subHours(2)->toDateTimeString());

    expect(array_column(routeRequests('&hours=24')['requests'], 'uuid'))->toBe([$recent->uuid])
        ->and(routeRequests('&hours=48')['matched'])->toBe(2);
});

it('puts a request without a recorded duration last', function () {
    $unknown = TelescopeEntryFactory::new()->type('request')
        ->content(['method' => 'GET', 'uri' => '/orders/1', 'response_status' => 200])
        ->withTag(RouteTag::for('GET', '/orders/{order}'))->create();
    $timed = routeRequest(5);

    expect(array_column(routeRequests()['requests'], 'uuid'))->toBe([$timed->uuid, $unknown->uuid]);
});

it('refuses a request without a method and route', function () {
    $this->getJson('/telescope-lens/performance/requests?route=/orders')->assertStatus(422);
    $this->getJson('/telescope-lens/performance/requests?method=GET')->assertStatus(422);
    $this->getJson('/telescope-lens/performance/requests?method=G%20T&route=/orders')->assertStatus(422);
    $this->getJson('/telescope-lens/performance/requests?method=get&route=/orders&order=bogus')
        ->assertOk()->assertJson(['method' => 'GET', 'order' => 'slowest', 'requests' => []]);
});

it('tags each recorded request with its method and route pattern', function () {
    RouteTag::register();
    RouteTag::register();   // registering twice adds one tag, not two

    Route::get('/orders/{order}', fn () => 'ok');
    $request = Illuminate\Http\Request::create('/orders/42', 'GET');
    $request->setRouteResolver(fn () => app('router')->getRoutes()->match($request));
    $this->app->instance('request', $request);

    $tags = fn (IncomingEntry $entry) => collect(Telescope::$tagUsing)->flatMap(fn ($tag) => $tag($entry))->all();

    expect($tags(IncomingEntry::make([])->type(EntryType::REQUEST)))->toBe(['route:GET /orders/{order}'])
        ->and($tags(IncomingEntry::make([])->type(EntryType::QUERY)))->toBe([])
        ->and(RouteTag::for('get', '/' . str_repeat('a', 300)))->toHaveLength(255);
});

it('finds the slowest across every chunk it reads', function () {
    foreach (range(1, 230) as $i) {
        routeRequest($i === 17 ? 5000 : 10 + $i % 50);   // the slowest is among the oldest
    }

    $data = routeRequests('&limit=3');

    expect($data['matched'])->toBe(230)
        ->and($data['scanned_all'])->toBeTrue()
        ->and($data['requests'][0]['duration'])->toEqual(5000)
        ->and($data['requests'])->toHaveCount(3);
});
