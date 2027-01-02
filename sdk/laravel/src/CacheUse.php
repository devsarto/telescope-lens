<?php

namespace Lens\Laravel;

use Closure;
use Illuminate\Cache\Events\CacheEvent;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyForgotten;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Cache\RateLimiter;
use Illuminate\Foundation\CacheBasedMaintenanceMode;
use Illuminate\Session\CacheBasedSessionHandler;

/**
 * How the application and its packages use the cache: how often in all, and the last keys. A value is sent only by choice, and a key
 * is masked as any text, because it can hold an address or a token.
 * A page can read hundreds of keys, so this is not run through Recorder::safely(): nothing in it can throw.
 */
final class CacheUse
{
    /** The events that are counted, and the name of the fact for each. */
    public const FACTS = [CacheHit::class => 'cache_hits', CacheMissed::class => 'cache_misses', KeyWritten::class => 'cache_writes', KeyForgotten::class => 'cache_deletes'];

    private const STEPS = [CacheHit::class => 'hit ', CacheMissed::class => 'missed ', KeyWritten::class => 'set ', KeyForgotten::class => 'forget '];

    /** Laravel's own use is not counted. Its locks, as those of the scheduler, have no events. */
    private const NOT_COUNTED = [CacheBasedSessionHandler::class => true, RateLimiter::class => true, CacheBasedMaintenanceMode::class => true];

    /** To see who asks takes longer than to count. Laravel reads its keys before the application does, so it is asked of the first reads only. */
    private const READS_LOOKED_AT = 20;

    private const MAX_KEY = 300;   // bytes

    /** From here to who called the cache: two of Lens, 3 or 4 of the dispatcher, 2 or 3 of the cache. */
    private const FRAMES = 10;

    /** Cache::flexible() keeps a second key, with the time, beside each of the application's. */
    private const SECOND_KEY = 'illuminate:cache:flexible:created:';

    /** @param bool $keepsKeys false: only the numbers */
    public function __construct(private readonly Recorder $recorder, private readonly bool $keepsKeys = true) {}

    /** All in one function: with 500 reads each further call is felt. */
    public function counter(string $event): Closure
    {
        $fact   = self::FACTS[$event];
        $step   = self::STEPS[$event];
        $isRead = $event === CacheHit::class || $event === CacheMissed::class;
        $hasValue = $event === CacheHit::class || $event === KeyWritten::class;

        return function (CacheEvent $event) use ($fact, $step, $isRead, $hasValue): void {
            $work = $this->recorder->innermost();
            $key  = is_string($event->key) ? $event->key : '';
            if ($work === null || isset($work->keysOfLaravel[$key]) || str_starts_with($key, self::SECOND_KEY)) {
                return;
            }
            if ((! $isRead || $work->cacheReads++ < self::READS_LOOKED_AT) && Caller::isOneOf(self::NOT_COUNTED, self::FRAMES)) {
                if ($isRead) {
                    $work->keysOfLaravel[$key] = true;   // it reads them again after the page, to say how many requests are left
                }

                return;
            }
            $work->totals[$fact]++;
            if ($this->keepsKeys) {
                $work->frequent('cache', $step . substr($key, 0, self::MAX_KEY), more: $hasValue && $this->recorder->more->has('cache_values') ? More::ofValue($key, $event->value) : []);
            }
        };
    }
}
