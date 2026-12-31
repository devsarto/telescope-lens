<?php

// The routes/web.php of the application that make.sh makes.

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

Route::get('/lens/normal/{id}', function (int $id) {
    foreach (range(1, 15) as $n) {
        DB::table('users')->where('id', $n)->where('email', 'jane@example.com')->first();
    }
    Log::info('normal page');

    return "order {$id}";
});
Route::get('/lens/error', fn () => throw new RuntimeException('it broke'));
Route::get('/lens/invite/{token}', fn () => 'welcome');
Route::get('/lens/view', fn () => view('lens-broken'));
Route::get('/lens/validation', fn (Request $request) => $request->validate(['name' => 'required']));
Route::get('/lens/sql', function () {
    $row = ['name' => 'Jane Doe', 'email' => 'jane@example.com', 'password' => 'a-secret-hash'];
    DB::table('users')->insert($row);
    DB::table('users')->insert($row);
});
Route::get('/lens/user', function () {
    $user = App\Models\User::factory()->create();
    Auth::login($user);

    return $user->id;
});
Route::get('/lens/exit', function () {
    DB::table('users')->count();
    echo 'bye';
    exit;
});
Route::get('/lens/memory', function () {
    ini_set('memory_limit', '40M');
    for ($all = []; ; $all[] = str_repeat('x', 100_000));
});
