<?php

use DevSarto\TelescopeLens\Span;
use DevSarto\TelescopeLens\TelescopeLens;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Workbench demo routes
|--------------------------------------------------------------------------
| Hit these to fill Telescope — and therefore Telescope Lens — with data:
|
|   /demo/ok              a healthy request with a few queries
|   /demo/checkout/{id}   throws from a service method (one issue, many hits)
|   /demo/inventory       throws a different exception class
|   /demo/report          a caught-and-reported exception plus an error log
|   /demo/slow            a slow request with a slow query (TELESCOPE_LENS_PERFORMANCE=true)
|   /demo/posts           the same query once per row: an N+1
|   /demo/orders/{id}     custom spans (TelescopeLens::span) around queries, nested
|
|   /demo/browser        a page with @lensErrors and buttons that throw in the browser
|
| Two scheduled tasks, for the Performance view: `testbench schedule:run`.
*/

final class DemoPaymentGateway
{
    public function charge(int $orderId): never
    {
        throw new RuntimeException("Payment gateway timeout for order #{$orderId}");
    }
}

final class DemoInventory
{
    public function reserve(string $sku): never
    {
        throw new DomainException("SKU {$sku} is out of stock");
    }
}

Route::get('/demo/ok', function () {
    DB::select('select 1 as one');
    DB::select('select 2 as two');

    return ['ok' => true];
});

Route::get('/demo/checkout/{id}', fn (int $id) => (new DemoPaymentGateway())->charge($id));

Route::get('/demo/inventory', fn () => (new DemoInventory())->reserve('TSHIRT-M'));

Route::get('/demo/report', function () {
    Log::error('Nightly export skipped', ['reason' => 'lock held']);

    try {
        throw new LogicException('Report totals do not add up');
    } catch (Throwable $e) {
        report($e);
    }

    return ['reported' => true];
});

Route::get('/demo/slow', function () {
    // A query that takes ~1.2 s on SQLite: a recursive count.
    DB::select('with recursive n(x) as (select 1 union all select x + 1 from n where x < 5000000) select count(*) as c from n');
    usleep(500_000);

    return ['slow' => true];
});

Route::get('/demo/posts', function () {
    $authors = [];
    foreach (range(1, 15) as $id) {
        // One lookup per post instead of one for all of them.
        $authors[] = DB::selectOne('select ? as id, ? as name', [$id, "Author {$id}"]);
    }

    return ['posts' => count($authors)];
});

Route::get('/demo/orders/{id}', function (int $id) {
    $order = TelescopeLens::span('order.load', function (Span $span) use ($id) {
        $order = DB::selectOne('select ? as id, ? as total', [$id, 129.90]);
        DB::select('select ? as line', [1]);
        $span->attribute('lines', 1);

        return $order;
    }, ['order' => $id]);

    $price = TelescopeLens::span('pricing.calculate', function () use ($order) {
        $tax = TelescopeLens::span('pricing.tax', function () use ($order) {
            usleep(30_000);
            DB::select('select ? as rate', [0.2]);

            return $order->total * 0.2;
        });
        DB::select('select ? as discount', [0]);

        return $order->total + $tax;
    });

    // A span that fails: marked FAILED in the timeline, the exception still handled by the app.
    try {
        TelescopeLens::span('loyalty.points', function () {
            usleep(10_000);
            throw new RuntimeException('Loyalty service unavailable');
        });
    } catch (RuntimeException $e) {
        report($e);   // shown inside the span on the timeline; points are added later
    }

    return ['order' => $id, 'total' => round($price, 2)];
});

Schedule::call(fn () => null)->name('demo:healthy')->everyMinute();
Schedule::call(fn () => throw new RuntimeException('Feed provider returned 503'))->name('demo:import-feed')->everyMinute();

// Crashes PHP's error handler never sees: kept by the shutdown capture.
Route::get('/demo/oom', function () {
    ini_set('memory_limit', '64M');
    $hog = [];
    while (true) {
        $hog[] = str_repeat('x', 1024 * 1024);
    }
});

Route::get('/demo/timeout', function () {
    set_time_limit(1);
    while (true) {
        hash('sha256', random_bytes(64));
    }
});

Route::get('/demo/browser', function () {
    // Work behind the page, so the timeline a browser error links to has something in it.
    TelescopeLens::span('cart.load', function () {
        DB::select('select ? as items', [3]);
        TelescopeLens::span('cart.prices', function () {
            usleep(40_000);
            DB::select('select ? as price', [129.90]);
        });
    });

    return \Illuminate\Support\Facades\Blade::render(<<<'HTML'
<!doctype html>
<html><head><title>Browser errors demo</title>@lensErrors</head>
<body>
  <h1>Browser errors demo</h1>
  <input id="card" value="4242 4242 4242 4242"> <input id="mail" value="jane@example.com">
  <button id="throw">window error</button>
  <button id="reject">unhandled rejection</button>
  <button id="secret">error with secrets</button>
  <button id="inertia">inertia:exception</button>
  <script>
    document.getElementById('throw').onclick = () => setTimeout(() => { null.total; }, 0);
    document.getElementById('reject').onclick = () => Promise.reject(new Error('Checkout promise rejected for order 4812'));
    document.getElementById('secret').onclick = () => setTimeout(() => {
      throw new Error('Charge failed token=abcdef123456 for ' + document.getElementById('mail').value + ' card ' + document.getElementById('card').value + ' GET ' + location.origin + '/pay?access=SECRETQ#frag');
    }, 0);
    document.getElementById('inertia').onclick = () => document.dispatchEvent(new CustomEvent('inertia:exception', { detail: { exception: new Error('Visit failed') } }));
  </script>
</body></html>
HTML);
});
