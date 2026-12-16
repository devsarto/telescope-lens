<?php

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
