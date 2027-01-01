<?php

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;

// The pages that browse.js opens. Each is an ordinary one: only what docs/browser.md says was added for Lens.
Route::get('/b/blade', static function () {
    Auth::setUser((new App\Models\User)->forceFill(['id' => 42, 'email' => 'jane@example.com']));

    return view('b-blade');
});
Route::get('/b/csp', static fn () => response(view('b-blade'))->header('Content-Security-Policy', "default-src 'none'; script-src 'self'; connect-src 'self'"));
// A page that had a Sentry of its own before Lens came.
Route::get('/b/own/{version}', static fn (string $version) => str_replace('<p>', "<script src=\"/own-{$version}.js\"></script><p>", view('b-blade')->render()))->whereIn('version', ['9', '11']);
Route::get('/b/vite', static fn () => view('b-vite'));
Route::get('/b/cached', static fn () => Cache::remember('b-cached', 600, static fn () => view('b-blade')->render()));
Route::get('/b/public', static fn () => response(view('b-blade'))->header('Cache-Control', 'public, max-age=0, s-maxage=600')->withoutCookie('x'))->withoutMiddleware('web');
// As from a cache that the application knows nothing of: made a minute ago.
Route::get('/b/old', static fn () => preg_replace_callback('/"time":(\d+)/', static fn (array $time): string => '"time":' . ($time[1] - 60_000), view('b-blade')->render()));
Route::get('/b/call/{name}', static fn (string $name): array => ['name' => $name]);
Route::get('/b/fails/{name}', static fn (string $name): never => throw new RuntimeException("the server broke for {$name}"));
// Another domain: config/cors.php of a new application allows this path.
Route::get('/api/b/{name}', static fn (string $name): array => ['name' => $name])->withoutMiddleware('web');
