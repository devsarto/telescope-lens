<?php

namespace Lens\Laravel\Tests;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Lens\Laravel\Recorder;
use Lens\Laravel\RecordRequest;
use RuntimeException;

final class OffTest extends TestCase
{
    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app);
        $app['config']->set('lens.enabled', false);
    }

    public function test_off_nothing_is_registered(): void
    {
        self::assertFalse($this->app['events']->hasListeners(QueryExecuted::class));
        self::assertFalse($this->app->bound(Recorder::class));
        self::assertFalse($this->app->make(Kernel::class)->hasMiddleware(RecordRequest::class));
        $this->get('/');
        report(new RuntimeException('x'));
        self::assertDirectoryDoesNotExist($this->inbox);
    }

    public function test_the_settings_come_from_the_environment(): void
    {
        $read = static function (array $env): array {
            foreach ($env as $name => $value) {
                $_ENV[$name] = $value;
            }
            try {
                return require __DIR__ . '/../config/lens.php';
            } finally {
                foreach ($env as $name => $value) {
                    unset($_ENV[$name]);
                }
            }
        };
        self::assertSame(['enabled' => true, 'inbox' => storage_path('lens/inbox'), 'ignore_paths' => ['up']], $read(['APP_ENV' => 'production']));
        self::assertFalse($read(['APP_ENV' => 'testing'])['enabled']);
        self::assertSame(['enabled' => false, 'inbox' => '/var/lens', 'ignore_paths' => ['up', 'admin/*']],
            $read(['LENS_ENABLED' => 'false', 'LENS_INBOX' => '/var/lens', 'LENS_IGNORE_PATHS' => 'up, admin/*,']));
    }
}
