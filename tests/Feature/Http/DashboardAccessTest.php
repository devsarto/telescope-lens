<?php

use DevSarto\TelescopeLens\TelescopeLensServiceProvider;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Gate;

/*
 * Who sees the dashboard outside `local`. A staging server is reachable, so being signed in is
 * not enough: somebody has to be named.
 */

function accessAs(string $environment): int
{
    app()->detectEnvironment(fn () => $environment);
    $user = (new User())->forceFill(['id' => 1, 'email' => 'someone@example.com']);

    return test()->actingAs($user)->getJson('/telescope-lens/issues')->getStatusCode();
}

/** Defines the gate again, as at boot, for the config of this test. */
function registerLensGate(): void
{
    $provider = app()->getProvider(TelescopeLensServiceProvider::class);
    (fn () => $this->registerGate())->call($provider);
}

it('lets nobody in where nobody was named', function (string $environment) {
    expect(accessAs($environment))->toBe(403);
})->with(['staging', 'development', 'production']);

it('stays open in local', function () {
    expect(accessAs('local'))->toBe(200);
});

it('follows Telescope\'s own gate when it is defined', function (bool $allowed) {
    Gate::define('viewTelescope', fn ($user) => $allowed);

    expect(accessAs('staging'))->toBe($allowed ? 200 : 403);
})->with([true, false]);

it('can use viewTelescope itself as its gate, defined or not', function () {
    config(['telescope-lens.authorization.gate' => 'viewTelescope']);
    registerLensGate();
    expect(accessAs('staging'))->toBe(403);

    Gate::define('viewTelescope', fn ($user) => $user->email === 'someone@example.com');
    expect(accessAs('staging'))->toBe(200);
});

it('does not replace a gate the application defined first', function () {
    Gate::define('seeErrors', fn ($user) => true);
    config(['telescope-lens.authorization.gate' => 'seeErrors']);
    registerLensGate();

    expect(accessAs('staging'))->toBe(200);
});
