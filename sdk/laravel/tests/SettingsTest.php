<?php

namespace Lens\Laravel\Tests;

use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Route;
use Lens\Laravel\LensServiceProvider;
use Lens\Laravel\Requests;
use RuntimeException;

final class SettingsTest extends TestCase
{
    public function test_what_is_missing_comes_from_the_package(): void
    {
        $this->app->instance('config_loaded_from_cache', true);   // so that Laravel adds nothing
        foreach ([null, [], ['enabled' => true, 'inbox' => null, 'ignore_paths' => null]] as $settings) {
            $this->app->forgetInstance(Requests::class);
            config(['lens' => $settings]);
            $_ENV['APP_ENV'] = 'production';
            try {
                (new LensServiceProvider($this->app))->register();
            } finally {
                unset($_ENV['APP_ENV']);
            }
            self::assertTrue($this->app->bound(Requests::class));
        }
    }

    public function test_nothing_that_goes_wrong_here_stops_the_application(): void
    {
        $this->app->forgetInstance(Requests::class);
        config(['lens.inbox' => ['not a folder']]);
        (new LensServiceProvider($this->app))->register();
        self::assertFalse($this->app->bound(Requests::class));

        config(['lens.inbox' => $this->inbox]);
        $this->app->instance('events', new class extends Dispatcher {
            public function listen($events, $listener = null)
            {
                throw new RuntimeException('broken');
            }
        });
        (new LensServiceProvider($this->app))->register();
        Route::get('/a', static fn (): string => 'ok');
        $this->get('/a')->assertOk();
    }
}
