<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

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
