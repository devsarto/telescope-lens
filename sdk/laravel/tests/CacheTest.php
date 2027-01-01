<?php

namespace Lens\Laravel\Tests;

use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\RateLimiter;
use Illuminate\Session\CacheBasedSessionHandler;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Session;

final class CacheTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array', 'cache.limiter' => 'array', 'cache.stores.quiet' => ['driver' => 'array', 'events' => false]]);
    }

    /** What the message of one page says of its cache. */
    private function facts(callable $page, array $middleware = []): ?array
    {
        Route::get('/page', static function () use ($page): string {
            $page();

            return 'ok';
        })->middleware($middleware);
        $this->get('/page')->assertOk();

        return $this->message()['facts'] ?? null;
    }

    public function test_the_use_of_the_cache_is_four_numbers(): void
    {
        $facts = $this->facts(static function (): void {
            Cache::put('token-of-jane', 'a');
            Cache::put('b', 'b', 60);
            Cache::get('token-of-jane');
            Cache::many(['token-of-jane', 'b', 'c']);
            Cache::remember('d', 60, static fn (): int => 1);
            Cache::forget('b');
        });
        self::assertSame(['cache_hits' => 3, 'cache_misses' => 2, 'cache_writes' => 3, 'cache_deletes' => 1], $facts);
    }

    public function test_no_key_and_no_step_is_sent(): void
    {
        Route::get('/page', static fn () => Cache::get('token-of-jane', 'ok'));
        $this->get('/page');
        $m = $this->message();
        self::assertStringNotContainsString('token-of-jane', json_encode($m));
        self::assertArrayNotHasKey('timeline', $m);
    }

    public function test_a_page_without_cache_says_nothing(): void
    {
        self::assertNull($this->facts(static fn () => null));
    }

    public function test_hundreds_of_keys_are_counted_and_the_next_page_starts_at_zero(): void
    {
        $read = static function (): void {
            for ($i = 0; $i < 500; $i++) {
                Cache::get(sha1((string) $i));   // looks like the key of a session or a rate limit
            }
        };
        self::assertSame(['cache_misses' => 500], $this->facts($read));
        $this->get('/page');
        self::assertSame(['cache_misses' => 500], $this->message()['facts']);
    }

    public function test_flexible_is_one_key(): void
    {
        $flexible = static fn () => Cache::flexible('a', [60, 120], static fn (): int => 1);
        self::assertSame(['cache_hits' => 1, 'cache_misses' => 1, 'cache_writes' => 1], $this->facts(static fn () => [$flexible(), $flexible()]));
    }

    public function test_what_laravel_keeps_there_itself_is_not_counted(): void
    {
        config(['session.driver' => 'in-cache', 'app.maintenance' => ['driver' => 'cache', 'store' => 'array']]);
        Session::extend('in-cache', static fn ($app) => new CacheBasedSessionHandler(clone $app['cache']->store('array'), 10));
        $written = 0;
        Event::listen(\Illuminate\Cache\Events\KeyWritten::class, static function () use (&$written): void {
            $written++;
        });
        $facts = $this->facts(static function (): void {
            app()->maintenanceMode()->active();
            app(RateLimiter::class)->tooManyAttempts('jane@example.com|127.0.0.1', 5);
            for ($i = 0; $i < 30; $i++) {
                Cache::get('a');
            }
            session()->regenerate();   // as after a login: it is written under another key
        }, ['web', 'throttle:5,1']);
        self::assertSame(['cache_misses' => 30], $facts);
        self::assertGreaterThan(0, $written, 'The session was written to the cache.');
    }

    public function test_a_store_without_events_stays_silent(): void
    {
        $value = null;
        self::assertNull($this->facts(static function () use (&$value): void {
            Cache::store('quiet')->put('a', 1);
            $value = Cache::store('quiet')->get('a');
        }));
        self::assertSame(1, $value);
    }

    public function test_the_listeners_of_the_application_still_run(): void
    {
        $seen = [];
        Event::listen(CacheHit::class, static function (CacheHit $event) use (&$seen): void {
            $seen[] = $event->key;
        });
        $this->facts(static fn () => [Cache::put('a', 1), Cache::get('a')]);
        self::assertSame(['a'], $seen);
    }

    public function test_a_job_has_its_own_numbers_beside_its_other_facts(): void
    {
        config(['queue.default' => 'sync']);
        Route::get('/page', static function (): string {
            Cache::get('a');
            dispatch(static function (): void {
                Cache::get('b');
                Cache::get('c');
            });

            return 'ok';
        });
        $this->get('/page')->assertOk();
        [$job, $request] = $this->messages();
        self::assertSame(['cache_misses' => 1], $request['facts']);
        self::assertSame(['queue' => 'sync', 'connection' => 'sync', 'attempt' => 1, 'cache_misses' => 2], $job['facts']);
    }
}
