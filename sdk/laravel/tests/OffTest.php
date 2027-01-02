<?php

namespace Lens\Laravel\Tests;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Lens\Laravel\Requests;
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
        self::assertFalse($this->app->bound(Requests::class));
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
                return array_filter(require __DIR__ . '/../config/lens.php', static fn (mixed $value): bool => $value !== null);
            } finally {
                foreach ($env as $name => $value) {
                    unset($_ENV[$name]);
                }
            }
        };
        self::assertSame(['enabled' => true, 'inbox' => storage_path('lens/inbox'), 'code' => true, 'log_levels' => ['error', 'critical', 'alert', 'emergency'], 'cache_keys' => true, 'send' => [], 'count_guests' => true, 'ignore_paths' => ['up'], 'ignore_jobs' => [], 'ignore_commands' => [], 'browser' => false], $read(['APP_ENV' => 'production']));
        self::assertFalse($read(['APP_ENV' => 'testing'])['enabled']);
        self::assertSame(['enabled' => false, 'inbox' => '/var/lens', 'code' => false, 'log_levels' => [], 'cache_keys' => false, 'send' => ['jobs', 'mails'], 'count_guests' => false, 'ignore_paths' => ['up', 'admin/*'], 'ignore_jobs' => ['App\\Jobs\\Ping'], 'ignore_commands' => ['a', 'b:*'], 'browser' => false],
            $read(['LENS_ENABLED' => 'false', 'LENS_CODE' => 'false', 'LENS_LOG_LEVELS' => '', 'LENS_CACHE_KEYS' => 'false', 'LENS_SEND' => 'jobs, mails', 'LENS_COUNT_GUESTS' => 'false', 'LENS_INBOX' => '/var/lens', 'LENS_IGNORE_PATHS' => 'up, admin/*,', 'LENS_IGNORE_JOBS' => 'App\\Jobs\\Ping', 'LENS_IGNORE_COMMANDS' => 'a,b:*']));
        self::assertSame(['database' => '/a', 'program' => '/b', 'port' => '1', 'memory_mb' => '2', 'keep_hours' => '3'],
            array_slice($read(['LENS_DATABASE' => '/a', 'LENS_PROGRAM' => '/b', 'LENS_PORT' => '1', 'LENS_MEMORY_MB' => '2', 'LENS_KEEP_HOURS' => '3']), 11));
        self::assertSame(['browser' => true, 'browser_origins' => 'https://a.test', 'browser_apis' => 'https://b.test', 'browser_address' => '127.0.0.1:1'],
            array_slice($read(['LENS_BROWSER' => 'true', 'LENS_BROWSER_ORIGINS' => 'https://a.test', 'LENS_BROWSER_APIS' => 'https://b.test', 'LENS_BROWSER_ADDRESS' => '127.0.0.1:1']), 10));
    }
}
