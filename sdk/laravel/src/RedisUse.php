<?php

namespace Lens\Laravel;

use Illuminate\Cache\RedisStore;
use Illuminate\Queue\RedisQueue;
use Illuminate\Redis\Events\CommandExecuted;
use Lens\Mask;

/** The commands that the application sends to Redis, each with its key. A value is sent only by choice. */
final class RedisUse
{
    /** The uses of the cache and the queue have steps of their own. */
    private const NOT_KEPT = [RedisStore::class => true, RedisQueue::class => true];

    /** From here to who sent the command: some of Lens, the dispatcher and the connection. */
    private const FRAMES = 20;

    /** What comes first in these is no key. */
    private const WITHOUT_KEY = ['eval', 'evalsha', 'script', 'auth', 'select', 'echo', 'ping'];

    /** These can carry the password of the server. */
    private const WITH_PASSWORD = ['auth', 'hello', 'acl', 'config', 'migrate'];

    /** What is in these comes by itself, or not at all. */
    private const NOT_COMMANDS = ['pipeline', 'transaction'];

    private const MAX_KEYS = 5;
    private const MAX_TEXT = 300;   // bytes

    /** @param bool $keepsKeys false: only the names of the commands */
    public function __construct(private readonly Recorder $recorder, private readonly bool $keepsKeys = true) {}

    public function executed(CommandExecuted $event): void
    {
        $work    = $this->recorder->innermost();
        $command = strtolower((string) $event->command);
        // Horizon has a connection of its own for what it notes of each job.
        if ($work === null || in_array($command, self::NOT_COMMANDS, true) || $event->connectionName === 'horizon' || Caller::isOneOf(self::NOT_KEPT, self::FRAMES)) {
            return;
        }
        $keys  = in_array($command, self::WITHOUT_KEY, true) ? '' : self::keys($event->parameters[0] ?? null);
        $shown = $this->keepsKeys ? $keys : '';
        $work->frequent('redis', substr(rtrim("{$command} {$shown}"), 0, self::MAX_TEXT), (float) $event->time,
            $this->recorder->more->has('cache_values') ? ['parameters' => in_array($command, self::WITH_PASSWORD, true) ? Mask::MASKED : More::ofValue($keys, $event->parameters)['value']] : []);
    }

    /** Of MGET and DEL they are a list. MSET has them before the values. */
    private static function keys(mixed $first): string
    {
        $keys = is_array($first) ? (array_is_list($first) ? $first : array_keys($first)) : [$first];

        return implode(' ', array_slice(array_filter($keys, static fn (mixed $key): bool => is_string($key) || is_int($key)), 0, self::MAX_KEYS));
    }
}
