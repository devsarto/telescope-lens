<?php

// The routes/web.php of the application that make.sh makes.

use App\LensMail;
use App\LensNotice;
use App\LensTask;
use App\Models\User;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\RecordsNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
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

// A new application sends its mails to the log.
Route::get('/lens/mails', function () {
    Cache::put('orders of jane@example.com', 2, 60);
    Cache::many(['orders of jane@example.com', 'settings']);
    Cache::get('orders of jane@example.com');
    Mail::to('jane@example.com')->cc('boss@example.com')->send(new LensMail);
    Notification::send(User::factory()->count(3)->make(), new LensNotice);

    return 'ok';
});

// For jobs.sh.
Route::get('/lens/job/{what}', function (string $what) {
    match ($what) {
        'sync'  => LensTask::dispatchSync($what),
        'after' => LensTask::dispatchAfterResponse($what),
        default => LensTask::dispatch($what),
    };

    return 'ok';
});

// For issues.php. All in one function, so that only the class and the text can keep two errors apart.
Route::get('/lens/issue/{what}/{value?}', function (string $what, string $value = '') {
    app(ExceptionHandler::class)->stopIgnoring([ModelNotFoundException::class, RecordsNotFoundException::class]);
    $row = ['name' => $value, 'email' => 'jane@example.com', 'password' => $value];
    match ($what) {
        'wrapped'        => throw new RuntimeException("order {$value} failed", 0, new LogicException('no stock', 0, new LogicException('truck is late'))),
        'two'            => [report(new RuntimeException('no mail')), report(new RuntimeException('no printer'))],
        'no-table'       => DB::table('shops')->where('id', $value)->get(),
        'no-other-table' => DB::table('trucks')->where('id', $value)->get(),
        'list'           => DB::table('vans')->whereIn('id', range(1, $value === '77' ? 1 : 3))->get(),
        'no-column'      => DB::table('users')->insert(['colour' => $value]),
        'no-other-column' => DB::table('users')->insert(['size' => $value]),
        'twice'          => [DB::table('users')->insert($row), DB::table('users')->insert($row)],
        'user'           => User::findOrFail($value),
        'other-model'    => (new class extends User {
            protected $table = 'users';
        })->findOrFail($value),
        'variable'       => $missing,
        'other-variable' => $absent,
        'key'            => $row['colour'],
        'other-key'      => $row['size'],
        'number-key'     => [][(int) $value],
        'property'       => (new stdClass)->colour,
        'other-property' => (new stdClass)->size,
        'of-null'        => User::find(0)->colour,
        'other-of-null'  => User::find(0)->size,
        'method'         => User::first()->colour(),
        'other-method'   => User::first()->size(),
        'type'           => strlen([]),
        'other-type'     => trim([]),
        'view'           => view('shop.colour'),
        'other-view'     => view('shop.size'),
        'route'          => route('colour'),
        'other-route'    => route('size'),
        'class'          => app('Colour'),
        'other-class'    => app('Size'),
        'config'         => DB::connection('colour'),
        'other-config'   => DB::connection('size'),
    };
});
