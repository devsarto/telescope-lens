<?php

namespace Lens\Laravel;

use Closure;
use Lens\Message;

/**
 * What happened during one piece of work, kept in memory with a limit on everything. Past a limit the
 * oldest goes: the last steps are the nearest to the error.
 */
final class Work
{
    private const MAX_NOTIFICATIONS = 50;   // different ones
    private const MAX_FREQUENT = 50;   // steps of each type that can come by hundreds and says little each time
    private const MAX_PLACES = 50;   // different statements whose place is looked up. To look costs more than a fast statement
    private const REPEATED = 10;   // and of the others when they ran so often: then somebody will want to know it
    private const MAX_LOGGED = 5;   // different lines of the log that are errors
    private const MAX_TEXT = 16_000;   // bytes of a statement or a log line. Much is masked before it is cut to its final length

    /** @var array<string, array{n: int, ms: float, driver: string, connection: ?string, place: array}> by statement */
    private array $queries = [];

    /** @var array<int, array> */
    private array $errors = [];

    /** @var array<string, array> errors that are only lines in the log, by their text. Apart, so that they push out no exception */
    private array $logged = [];

    /** @var list<array{type: string, at: float, ms: float, of: string|int}> "of" is a key of the lists above, or a text */
    private array $steps = [];

    /**
     * By notification and channel, each one step. Not among the other steps: it is the first of what can be hundreds, such
     * as the queries of each receiver, and would be the first to go.
     *
     * @var array<string, array{at: float, n: int, sent: int, failed: int, ms: float}>
     */
    private array $notifications = [];

    /**
     * The last of what can be hundreds, by type: uses of the cache, events, jobs that were put on a queue and the like. Apart from the other steps, which they would push out.
     *
     * @var array<string, list<array{type: string, at: float, ms: float, of: string}>>
     */
    private array $frequent = ['cache' => [], 'event' => [], 'job' => [], 'model' => [], 'gate' => [], 'redis' => []];

    /** How often the cache was used in all, by the name of the fact: see CacheUse. A 0 is not sent. */
    public array $totals = ['cache_hits' => 0, 'cache_misses' => 0, 'cache_writes' => 0, 'cache_deletes' => 0];

    public int $cacheReads = 0;

    /** @var array<string, true> read from the cache by Laravel itself, and not counted */
    public array $keysOfLaravel = [];

    /** A pattern of statements that are not its own. Empty: all are */
    public string $leftOut = '';

    private int $errorCount = 0;

    /** Whether something is missing. */
    private bool $isCut = false;

    /** @param array $about fields of its message: kind, name, trace. Of a request they are known at the end */
    public function __construct(public array $about, public readonly float $startedAt) {}

    /** @param ?Closure $place gives the file and the line it was called from, see Errors::caller. Asked once for a statement */
    public function query(string $sql, float $ms, string $driver, ?string $connection = null, ?Closure $place = null, array $more = []): void
    {
        $sql = self::cut($sql);
        if ($this->leftOut !== '' && preg_match($this->leftOut, $sql) === 1) {
            return;
        }
        $this->queries[$sql] ??= ['n' => 0, 'ms' => 0.0, 'driver' => $driver, 'connection' => $connection, 'place' => []];
        $n = ++$this->queries[$sql]['n'];
        $this->queries[$sql]['ms'] += $ms;
        if ($place !== null && $this->queries[$sql]['place'] === [] && ($n === 1 ? count($this->queries) <= self::MAX_PLACES : $n === self::REPEATED)) {
            $this->queries[$sql]['place'] = $place();
        }
        $this->trim($this->queries, Message::MAX_QUERIES);
        $this->step('query', $sql, $ms, $more);
    }

    /** @param non-empty-list<array> $errors a reported one, and the ones that led to it */
    public function errors(array $errors, bool $isCut): void
    {
        $this->step('error', $this->errorCount);
        foreach ($errors as $error) {
            $this->errors[$this->errorCount++] = $error;
        }
        $this->trim($this->errors, Message::MAX_ERRORS);
        $this->isCut = $this->isCut || $isCut;
    }

    /** @param Closure $error gives it as Errors::logged does. Asked once for each text: a loop can write the same by thousands */
    public function logged(string $text, Closure $error): void
    {
        $text = self::cut($text);
        if (isset($this->logged[$text])) {
            return;
        }
        if (count($this->logged) < self::MAX_LOGGED) {
            $this->logged[$text] = $error();
        } else {
            $this->isCut = true;
        }
    }

    /** One receiver more, see Notifications. Past the limit it is a new one that is left out, or the numbers of the others were wrong. */
    public function notification(string $what): void
    {
        if (! isset($this->notifications[$what]) && count($this->notifications) >= self::MAX_NOTIFICATIONS) {
            $this->isCut = true;

            return;
        }
        $this->notifications[$what] ??= ['at' => microtime(true) * 1000, 'n' => 0, 'sent' => 0, 'failed' => 0, 'ms' => 0.0];
        $this->notifications[$what]['n']++;
    }

    public function notified(string $what, bool $isFailed, float $ms): void
    {
        if (! isset($this->notifications[$what])) {
            return;
        }
        $this->notifications[$what][$isFailed ? 'failed' : 'sent']++;
        $this->notifications[$what]['ms'] += $ms;
    }

    public static function receivers(int $n): string
    {
        return $n === 1 ? '1 receiver' : "{$n} receivers";
    }

    /** @param array $more what is sent of it besides, see the class More */
    public function step(string $type, string|int $of, float $ms = 0, array $more = []): void
    {
        $this->steps[] = ['type' => $type, 'at' => microtime(true) * 1000 - $ms, 'ms' => $ms, 'of' => is_string($of) ? self::cut($of) : $of, 'more' => $more];
        $this->trim($this->steps, Message::MAX_STEPS);
    }

    /** @param 'cache'|'event'|'job'|'model'|'gate'|'redis' $type For hundreds of calls: nothing is looked at here */
    public function frequent(string $type, string $of, float $ms = 0, array $more = []): void
    {
        $this->frequent[$type][] = ['type' => $type, 'at' => microtime(true) * 1000 - $ms, 'ms' => $ms, 'of' => $of, 'more' => $more];
        if (count($this->frequent[$type]) >= 2 * self::MAX_FREQUENT) {
            $this->keepLast($type);
        }
    }

    private function keepLast(string $type): void
    {
        if (count($this->frequent[$type]) > self::MAX_FREQUENT) {
            $this->frequent[$type] = array_slice($this->frequent[$type], -self::MAX_FREQUENT);
            $this->isCut = $this->isCut || $type !== 'cache';   // of the cache the totals say how many there were
        }
    }

    /** @return array as Message wants it: what is known of it, queries, errors, timeline and details_dropped */
    public function toArray(): array
    {
        // Of too many queries and steps Message keeps the last, but of too many errors the first.
        $errors = array_slice($this->errors, -Message::MAX_ERRORS, null, true);
        // Without the one it led to, a cause would be shown as what failed.
        while (current($errors)['cause'] ?? false) {
            unset($errors[key($errors)]);
        }
        // Last, so that the first error is why the work failed.
        $logged = array_slice(array_values($this->logged), 0, max(0, Message::MAX_ERRORS - count($errors)));
        array_map($this->keepLast(...), array_keys($this->frequent));
        $room    = Message::MAX_STEPS - count($this->notifications) - array_sum(array_map('count', $this->frequent));
        $isCut   = $this->isCut || count($errors) < count($this->errors) || count($logged) < count($this->logged) || count($this->steps) > $room;
        // Statements that differ only in the values written into them are one.
        $queries = $places = [];
        foreach ($this->queries as $sql => $query) {
            $clean = Sql::statement((string) $sql, $query['driver']);
            $queries[$clean] ??= ['sql' => $clean, 'n' => 0, 'ms' => 0.0, 'connection' => $query['connection']];
            $queries[$clean] += $query['place'];   // the first that is known
            $queries[$clean]['n']  += $query['n'];
            $queries[$clean]['ms'] += $query['ms'];
            $places['query'][$sql] = $clean;
        }
        $order  = array_flip(array_keys($queries));
        $places = [
            'query' => array_map(static fn (string $clean): int => $order[$clean], $places['query'] ?? []),
            'error' => array_flip(array_keys($errors)),
        ];

        $timeline = [];
        foreach ($this->withOthers(array_slice($this->steps, -$room)) as $step) {
            $entry = ['type' => $step['type'], 'at' => $step['at'] - $this->startedAt * 1000, 'ms' => $step['ms'], 'more' => $step['more'] ?? []];
            // -1, of one that is gone: Message leaves the step out and says so.
            $timeline[] = $entry + (isset($places[$step['type']])
                ? ['ref' => $places[$step['type']][$step['of']] ?? -1]
                : ['text' => Sql::message((string) $step['of'])]);
        }

        return ['facts' => ($this->about['facts'] ?? []) + array_filter($this->totals)] + $this->about + [
            'time'            => (int) ($this->startedAt * 1000),
            'queries'         => array_values($queries),
            'errors'          => [...array_values($errors), ...$logged],
            'timeline'        => $timeline,
            'details_dropped' => $isCut,
        ];
    }

    /** Each goes before the first step that began after it. */
    private function withOthers(array $steps): array
    {
        $others = array_merge(...array_values($this->frequent));
        foreach ($this->notifications as $what => $sent) {
            $others[] = ['type' => 'notification', 'of' => self::notificationText($what, $sent)] + $sent;
        }
        usort($others, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        $all  = [];
        $next = 0;
        foreach ($others as $other) {
            while (isset($steps[$next]) && $steps[$next]['at'] < $other['at']) {
                $all[] = $steps[$next++];
            }
            $all[] = $other;
        }

        return [...$all, ...array_slice($steps, $next)];
    }

    private static function notificationText(string $what, array $sent): string
    {
        $problems = [];
        foreach (['failed' => $sent['failed'], 'not sent' => $sent['n'] - $sent['sent'] - $sent['failed']] as $how => $n) {
            if ($n > 0) {
                $problems[] = $sent['n'] === 1 ? $how : "{$n} {$how}";
            }
        }

        return "{$what} to " . self::receivers($sent['n']) . ($problems === [] ? '' : ' (' . implode(', ', $problems) . ')');
    }

    private static function cut(string $text): string
    {
        return strlen($text) > self::MAX_TEXT ? substr($text, 0, self::MAX_TEXT) : $text;
    }

    /** Only at twice the limit, so that a long list is not copied at every step. */
    private function trim(array &$list, int $limit): void
    {
        if (count($list) > 2 * $limit) {
            $list = array_slice($list, -$limit, null, true);
            $this->isCut = true;
        }
    }
}
