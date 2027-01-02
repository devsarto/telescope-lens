<?php

namespace Lens\Laravel\Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Lens\Laravel\Errors;
use RuntimeException;

/** Lines in the log that are errors. */
final class LogTest extends TestCase
{
    /** @var array<string, mixed> what differs from the settings of everybody */
    private static array $settings = [];

    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app);
        $app['config']->set(['logging.default' => 'null', 'lens.log_levels' => ['error', 'critical', 'alert', 'emergency']]);
        $app['config']->set(self::$settings);
    }

    protected function tearDown(): void
    {
        self::$settings = [];
        parent::tearDown();
    }

    private function page(callable $page): array
    {
        Route::get('/page', static function () use ($page): string {
            $page();

            return 'ok';
        });
        $this->get('/page');

        return $this->message();
    }

    public function test_an_error_in_the_log_is_an_error_of_a_request_that_went_well(): void
    {
        $m = $this->page(static function (): void {
            Log::error('Order 4812 failed for jane@example.com', ['card' => 'jane-secret']);
            Log::warning('stock is low');
        });
        self::assertSame(['ok', 200], [$m['outcome'], $m['status']]);
        self::assertCount(1, $m['errors']);
        self::assertSame('log.error', $m['errors'][0]['class']);
        self::assertStringStartsWith('Order 4812 failed for ', $m['errors'][0]['message']);
        self::assertSame(['log', 'log'], array_column($m['timeline'], 'type'));
        self::assertStringNotContainsString('jane', json_encode([$m['errors'][0]['message'], $m['timeline']]));
    }

    public function test_it_has_the_place_in_the_code_that_wrote_it(): void
    {
        $calls = [
            ['file' => '/app/lens/src/Recorder.php', 'line' => 1, 'function' => 'logged'],
            ['file' => '/app/vendor/laravel/Logger.php', 'line' => 2, 'function' => 'dispatch'],
            ['file' => __FILE__, 'line' => __LINE__, 'class' => 'Facade', 'type' => '::', 'function' => 'error'],
            ['file' => '/app/vendor/laravel/Route.php', 'line' => 4, 'class' => 'Shop', 'type' => '->', 'function' => 'close'],
        ];
        $frame = (new Errors(__DIR__))->logged('ERROR', 'text', $calls)['frames'][0];
        self::assertSame(['LogTest.php', $calls[2]['line'], true, 'Shop->close'], [$frame['file'], $frame['line'], $frame['in_app'], $frame['function']]);
        self::assertStringContainsString("'class' => 'Facade'", $frame['code']);
        self::assertSame([], (new Errors('/elsewhere'))->logged('error', 'text', $calls)['frames']);
    }

    public function test_one_with_an_exception_is_none(): void
    {
        $m = $this->page(static function (): void {
            report($e = new RuntimeException('told'));
            Log::error('the same', ['exception' => $e]);
            Log::error('another', ['exception' => new RuntimeException('not told')]);
        });
        self::assertSame(['told'], array_column($m['errors'], 'message'));
    }

    public function test_it_comes_after_what_failed_and_pushes_nothing_out(): void
    {
        $m = $this->page(static function (): void {
            for ($n = 0; $n < 1000; $n++) {
                Log::error('in a loop');
                Log::critical("different {$n}");
            }
            throw new RuntimeException('it failed');
        });
        self::assertSame('failed', $m['outcome']);
        self::assertSame(['it failed', 'in a loop', 'different 0', 'different 1', 'different 2', 'different 3'], array_column($m['errors'], 'message'));
        self::assertTrue($m['details_dropped']);
        self::assertSame('log.critical', $m['errors'][2]['class']);
    }

    public function test_in_a_command_it_comes_at_once_and_the_command_did_not_fail(): void
    {
        $this->app[Kernel::class]->rerouteSymfonyCommandEvents();   // Laravel does not in tests
        Artisan::command('orders:watch', function (): void {
            Log::error('one is open');
        });
        Artisan::call('orders:watch');
        [$error, $command] = $this->messages();
        self::assertSame(['error', 'log.error', $command['trace']], [$error['kind'], $error['errors'][0]['class'], $error['trace']]);
        self::assertSame(['command', 'ok', ['error: one is open']], [$command['kind'], $command['outcome'], array_column($command['timeline'], 'text')]);
        self::assertArrayNotHasKey('errors', $command);
    }

    public function test_outside_of_any_work_it_comes_alone(): void
    {
        Log::alert('nobody asked');
        $m = $this->message();
        self::assertSame(['error', 'log.alert', 'nobody asked'], [$m['kind'], $m['errors'][0]['class'], $m['errors'][0]['message']]);
    }

    public function test_the_levels_can_be_chosen(): void
    {
        self::$settings = ['lens.log_levels' => ['Warning']];
        $this->refreshApplication();
        $m = $this->page(static function (): void {
            Log::error('no issue');
            Log::warning('an issue');
        });
        self::assertSame(['log.warning'], array_column($m['errors'], 'class'));
    }
}
