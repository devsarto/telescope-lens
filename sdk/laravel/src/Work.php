<?php

namespace Lens\Laravel;

use Lens\Message;

/**
 * What happened during one piece of work, kept in memory with a limit on everything. Past a limit the
 * oldest goes: the last steps are the nearest to the error.
 */
final class Work
{
    private const MAX_TEXT = 16_000;   // bytes of a statement or a log line. Much is masked before it is cut to its final length

    /** @var array<string, array{n: int, ms: float, driver: string}> by statement */
    private array $queries = [];

    /** @var array<int, array> */
    private array $errors = [];

    /** @var list<array{type: string, at: float, ms: float, of: string|int}> "of" is a key of the lists above, or a text */
    private array $steps = [];

    private int $errorCount = 0;

    /** Whether something is missing. */
    private bool $isCut = false;

    /** @param array $about fields of its message: kind, name, trace. Of a request they are known at the end */
    public function __construct(public array $about, public readonly float $startedAt) {}

    public function query(string $sql, float $ms, string $driver): void
    {
        $sql = self::cut($sql);
        $this->queries[$sql] ??= ['n' => 0, 'ms' => 0.0, 'driver' => $driver];
        $this->queries[$sql]['n']++;
        $this->queries[$sql]['ms'] += $ms;
        $this->trim($this->queries, Message::MAX_QUERIES);
        $this->step('query', $sql, $ms);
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

    public function step(string $type, string|int $of, float $ms = 0): void
    {
        $this->steps[] = ['type' => $type, 'at' => microtime(true) * 1000 - $ms, 'ms' => $ms, 'of' => is_string($of) ? self::cut($of) : $of];
        $this->trim($this->steps, Message::MAX_STEPS);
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
        $isCut   = $this->isCut || count($errors) < count($this->errors);
        // Statements that differ only in the values written into them are one.
        $queries = $places = [];
        foreach ($this->queries as $sql => $query) {
            $clean = Sql::statement((string) $sql, $query['driver']);
            $queries[$clean] ??= ['sql' => $clean, 'n' => 0, 'ms' => 0.0];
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
        foreach ($this->steps as $step) {
            $entry = ['type' => $step['type'], 'at' => $step['at'] - $this->startedAt * 1000, 'ms' => $step['ms']];
            // -1, of one that is gone: Message leaves the step out and says so.
            $timeline[] = $entry + (isset($places[$step['type']])
                ? ['ref' => $places[$step['type']][$step['of']] ?? -1]
                : ['text' => Sql::message((string) $step['of'])]);
        }

        return $this->about + [
            'time'            => (int) ($this->startedAt * 1000),
            'queries'         => array_values($queries),
            'errors'          => array_values($errors),
            'timeline'        => $timeline,
            'details_dropped' => $isCut,
        ];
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
