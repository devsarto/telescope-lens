<?php

namespace Lens;

use Throwable;

/**
 * Makes one line for the inbox, in the format of protocol/README.md. Whatever it is given, the line
 * follows that format: the core refuses a whole message for one wrong value.
 */
final class Message
{
    private const MAX_LINE    = 1024 * 1024;
    private const MAX_INPUT   = 16 * 1024;
    private const MAX_ERRORS  = 10;
    private const MAX_FRAMES  = 100;
    private const MAX_QUERIES = 200;
    private const MAX_STEPS   = 500;
    private const MAX_COUNT   = 1_000_000_000;
    private const MAX_MS      = 31_536_000_000;   // a year

    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

    /**
     * The fields have the names and meaning of the format, but any length, and are not masked yet.
     * `v` and `id` are added here. `time` is now when left out, `outcome` follows from the status or the errors.
     *
     * @param array{
     *     kind: 'request'|'job'|'command'|'cron'|'error',
     *     app: array{sdk: array{name: string, version: string}, release?: ?string, environment?: ?string},
     *     time?: int, trace?: ?string, name?: string, path?: ?string, outcome?: 'ok'|'failed'|'skipped',
     *     status?: int, ms?: float, user?: string|int|null, input?: array,
     *     errors?: list<array{class: string, message?: string, frames?: list<array{file?: ?string, line?: ?int, column?: ?int, function?: ?string, in_app?: bool}>}>,
     *     queries?: list<array{sql: string, n: int, ms?: float}>,
     *     timeline?: list<array{type: string, at?: float, ms?: float, ref?: int, text?: string}>
     * } $data
     * @return ?string null when there is nothing to send: an unknown kind, work without a name, or an error without errors
     */
    public static function line(array $data): ?string
    {
        try {
            $message = self::message($data);

            return $message === null ? null : self::fit($message);
        } catch (Throwable) {
            return null;   // monitoring never becomes the application's problem
        }
    }

    private static function message(array $data): ?array
    {
        $kind   = $data['kind'] ?? '';
        $name   = Mask::text((string) ($data['name'] ?? ''), 200);
        $errors = array_map(self::error(...), array_slice(array_values($data['errors'] ?? []), 0, self::MAX_ERRORS));
        if (! in_array($kind, ['request', 'job', 'command', 'cron', 'error'], true) || ($kind === 'error' ? $errors === [] : $name === '')) {
            return null;
        }

        $queries  = array_map(self::query(...), array_slice(array_values($data['queries'] ?? []), 0, self::MAX_QUERIES));
        $timeline = self::timeline($data['timeline'] ?? [], count($queries), count($errors));
        $trace    = (string) ($data['trace'] ?? '');

        return self::withoutEmpty([
            'v'        => 1,
            'id'       => bin2hex(random_bytes(16)),
            'kind'     => $kind,
            'time'     => self::time($data['time'] ?? null),
            'trace'    => preg_match('/^(?!0+$)[0-9a-f]{32}$/D', $trace) === 1 ? $trace : null,
            'app'      => self::app($data['app'] ?? []),
            'name'     => $name,
            'path'     => Mask::text(preg_replace('/[?#].*/s', '', (string) ($data['path'] ?? '')) ?? '', 1000),
            ...($kind === 'error' ? [] : self::result($kind, $data, $errors !== [])),
            'user'     => self::user((string) ($data['user'] ?? '')),
            'input'    => self::input($data['input'] ?? []),
            'errors'   => $errors,
            'queries'  => $queries,
            'timeline' => $timeline,
            'details_dropped' => count($data['queries'] ?? []) > count($queries)
                || count($data['timeline'] ?? []) > count($timeline)
                || count($data['errors'] ?? []) > count($errors),
        ]);
    }

    /** Leaves out details until the message fits. What is left at the end always does. */
    private static function fit(array $message): string
    {
        $line = json_encode($message, self::JSON);
        foreach (['timeline', 'queries', 'input'] as $detail) {
            if (strlen($line) > self::MAX_LINE && isset($message[$detail])) {
                unset($message[$detail]);
                $message['details_dropped'] = true;
                $line = json_encode($message, self::JSON);
            }
        }
        if (strlen($line) > self::MAX_LINE) {
            $message['errors'] = array_slice($message['errors'], 0, 1);
            $message['details_dropped'] = true;
            $line = json_encode($message, self::JSON);
        }

        return $line;
    }

    private static function time(mixed $time): int
    {
        return is_int($time) && $time >= 1_000_000_000_000 && $time <= 9_999_999_999_999 ? $time : (int) (microtime(true) * 1000);
    }

    private static function app(array $app): array
    {
        return self::withoutEmpty([
            'release'     => Utf8::cut((string) ($app['release'] ?? ''), 200),
            'environment' => Utf8::cut((string) ($app['environment'] ?? ''), 100),
            'sdk'         => [
                'name'    => Utf8::cut((string) ($app['sdk']['name'] ?? ''), 100) ?: 'unknown',
                'version' => Utf8::cut((string) ($app['sdk']['version'] ?? ''), 100) ?: 'unknown',
            ],
        ]);
    }

    /** A number is an id, also when it happens to pass for a card. Other text can be an e-mail address. */
    private static function user(string $id): string
    {
        return preg_match('/^\d{1,20}$/D', $id) === 1 ? $id : Mask::text($id, 200);
    }

    /** How the work ended. */
    private static function result(string $kind, array $data, bool $hasErrors): array
    {
        $outcome = $data['outcome'] ?? '';
        if ($outcome === 'skipped' && ($kind === 'job' || $kind === 'cron')) {
            return ['outcome' => 'skipped', 'ms' => 0];
        }
        $result = ['outcome' => $outcome, 'ms' => self::number($data['ms'] ?? 0, 0, self::MAX_MS)];
        if ($kind === 'request') {
            $result['status'] = (int) self::number($data['status'] ?? ($hasErrors ? 500 : 200), 100, 599);
            $hasErrors        = $result['status'] >= 500;   // a page can report an error and still be served
        }
        if ($outcome !== 'ok' && $outcome !== 'failed') {
            $result['outcome'] = $hasErrors ? 'failed' : 'ok';
        }

        return $result;
    }

    private static function input(array $input): ?object
    {
        // Escaping can make text up to 6 times as long, so what is kept is only known to fit afterwards.
        for ($bytes = 14_000; $input !== [] && $bytes > 1000; $bytes = intdiv($bytes, 2)) {
            $kept = (object) Mask::input($input, $bytes);   // an object, also when it was sent as a list
            if (strlen(json_encode($kept, self::JSON)) <= self::MAX_INPUT) {
                return $kept;
            }
        }

        return null;
    }

    private static function error(array $error): array
    {
        return self::withoutEmpty([
            'class'   => Utf8::cut((string) ($error['class'] ?? ''), 300) ?: 'Error',
            'message' => Mask::text((string) ($error['message'] ?? ''), 2000),
            'frames'  => array_map(self::frame(...), array_slice(array_values($error['frames'] ?? []), 0, self::MAX_FRAMES)),
        ]);
    }

    private static function frame(array $frame): array|object
    {
        $kept = self::withoutEmpty([
            'file'     => Utf8::cut((string) ($frame['file'] ?? ''), 1000),
            'line'     => (int) self::number($frame['line'] ?? 0, 0, self::MAX_COUNT),
            'column'   => (int) self::number($frame['column'] ?? 0, 0, self::MAX_COUNT),
            'function' => Utf8::cut((string) ($frame['function'] ?? ''), 300),
            'in_app'   => (bool) ($frame['in_app'] ?? false),
        ]);

        return $kept === [] ? (object) [] : $kept;
    }

    /** Never left out, whatever is wrong with it: the timeline points to queries by their place. */
    private static function query(array $query): array
    {
        return [
            'sql' => Mask::text((string) ($query['sql'] ?? ''), 2000) ?: '?',
            'n'   => (int) self::number($query['n'] ?? 1, 1, self::MAX_COUNT),
            'ms'  => self::number($query['ms'] ?? 0, 0, self::MAX_MS),
        ];
    }

    private static function timeline(array $steps, int $queries, int $errors): array
    {
        $kept = [];
        foreach ($steps as $step) {
            if (count($kept) === self::MAX_STEPS) {
                break;
            }
            $type = Utf8::cut((string) ($step['type'] ?? ''), 50);
            $ref  = $step['ref'] ?? -1;
            $last = match ($type) { 'query' => $queries, 'error' => $errors, default => null };
            if ($type === '' || ($last !== null && (! is_int($ref) || $ref < 0 || $ref >= $last))) {
                continue;   // it points to a query or an error that is not in the message
            }
            $entry = ['type' => $type, 'at' => self::number($step['at'] ?? 0, -self::MAX_MS, self::MAX_MS)];
            if (($ms = self::number($step['ms'] ?? 0, 0, self::MAX_MS)) > 0) {
                $entry['ms'] = $ms;
            }
            if ($last !== null) {
                $entry['ref'] = $ref;
            } elseif (($text = Mask::text((string) ($step['text'] ?? ''), 1000)) !== '') {
                $entry['text'] = $text;
            }
            $kept[] = $entry;
        }

        return $kept;
    }

    private static function number(mixed $value, int $min, int $max): int|float
    {
        $value = is_int($value) || (is_float($value) && ! is_nan($value)) ? $value : 0;

        return max($min, min($max, is_float($value) ? round($value, 2) : $value));
    }

    /** The format has no empty values: a field without one is left out. A number stays, except where 0 says "not known". */
    private static function withoutEmpty(array $fields): array
    {
        return array_filter($fields, static fn (mixed $value, string $field): bool => $value !== null && $value !== '' && $value !== [] && $value !== false
            && ! ($value === 0 && ($field === 'line' || $field === 'column')), ARRAY_FILTER_USE_BOTH);
    }
}
