<?php

namespace Lens;

use Stringable;
use Throwable;

/**
 * Makes one line for the inbox, in the format of protocol/README.md. Whatever it is given, the line
 * follows that format: the core refuses a whole message for one wrong value. A value that cannot be
 * used is left out, and `details_dropped` says so: it must never cost the error it came with.
 */
final class Message
{
    private const MAX_LINE    = 1024 * 1024;
    private const MAX_INPUT   = 16 * 1024;
    private const MAX_MORE    = 64 * 1024;
    private const MAX_MORE_OF_STEP  = 16 * 1024;
    private const MAX_MORE_OF_STEPS = 128 * 1024;   // together
    private const ADDRESSES   = ['from' => 0, 'to' => 0, 'cc' => 0, 'bcc' => 0];
    /** Longer lists are cut. */
    public const MAX_ERRORS  = 10;
    public const MAX_FRAMES  = 100;
    public const MAX_QUERIES = 200;
    public const MAX_STEPS   = 500;
    public const MAX_FACTS   = 20;
    private const MAX_CODE    = 4000;
    private const MAX_COUNT   = 1_000_000_000;
    private const MAX_MS      = 31_536_000_000;   // a year

    /** Bytes of statements to mask in one message, and as much for log lines. Masking is most of the work: this keeps it to a few ms. */
    private const MAX_MASKED  = 64 * 1024;

    private const KINDS = ['request', 'job', 'command', 'cron', 'error'];
    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

    private bool $dropped = false;

    /** A line in the log that is an error has this before its level as its class. It does not mean that the work failed. */
    public const LOGGED = 'log.';

    private function __construct() {}

    /**
     * The fields have the names and meaning of the format, but any length, and are not masked yet.
     * `app.release` is the commit when it is left out. `v` and `id` are added here. `time` is now when left out, `outcome` follows from the status or the errors.
     *
     * @param array{
     *     kind: 'request'|'job'|'command'|'cron'|'error',
     *     app: array{sdk: array{name: string, version: string}, release?: ?string, commit?: ?string, environment?: ?string, host?: ?string, language?: ?string, framework?: ?string},
     *     time?: int, trace?: ?string, name?: string, path?: ?string, outcome?: 'ok'|'failed'|'skipped',
     *     status?: int, ms?: float, user?: string|int|null, input?: array, more?: array,
     *     facts?: array<string, string|int|float|bool|null>,
     *     errors?: list<array{class: string, message?: string, frames?: list<array{file?: ?string, line?: ?int, column?: ?int, function?: ?string, in_app?: bool, code?: string, code_from?: int}>, cause?: bool}>,
     *     queries?: list<array{sql: string, n: int, ms?: float, file?: ?string, line?: ?int, connection?: ?string}>,
     *     timeline?: list<array{type: string, at?: float, ms?: float, ref?: int, text?: string, more?: array}>,
     *     details_dropped?: bool
     * } $data
     * @return ?string null when there is nothing to send: an unknown kind or `error`, without errors
     */
    public static function line(array $data): ?string
    {
        try {
            $message = (new self)->message($data);

            return $message === null ? null : self::fit($message);
        } catch (Throwable) {
            return null;   // monitoring never becomes the application's problem
        }
    }

    private function message(array $data): ?array
    {
        $this->dropped = ($data['details_dropped'] ?? false) === true;   // by the caller
        $errors = $this->errors($data['errors'] ?? []);
        $kind   = $data['kind'] ?? null;
        if (! in_array($kind, self::KINDS, true)) {
            $kind = 'error';
            $this->dropped = true;
        }
        if ($kind === 'error' && $errors === []) {
            return null;
        }
        $all     = $this->list($data, 'queries');
        $queries = $this->queries($all);
        $trace   = $this->text($data, 'trace');

        $message = [
            'v'        => 1,
            'id'       => bin2hex(random_bytes(16)),
            'kind'     => $kind,
            'time'     => $this->time($data),
            'trace'    => preg_match('/^(?!0+$)[0-9a-f]{32}$/D', $trace) === 1 ? $trace : null,
            'app'      => $this->app($this->list($data, 'app')),
            'name'     => Mask::name($this->text($data, 'name'), 200) ?: ($kind === 'error' ? null : '(no name)'),
            'path'     => Mask::text(self::withoutQuery($this->text($data, 'path')), 1000),
            ...($kind === 'error' ? [] : $this->result($kind, $data, self::hasFailure($errors))),
            'user'     => self::user($this->text($data, 'user')),
            'input'    => self::input($this->list($data, 'input')),
            'more'     => self::more($this->list($data, 'more'), self::MAX_MORE),
            'facts'    => $this->facts($this->list($data, 'facts')),
            'errors'   => $errors,
            'queries'  => $queries,
            'timeline' => $this->timeline($this->list($data, 'timeline'), count($all) - count($queries), count($queries), count($errors)),
        ];

        return self::withoutEmpty($message + ['details_dropped' => $this->dropped]);
    }

    /** Leaves out details until the message fits. What is left at the end always does. */
    private static function fit(array $message): string
    {
        $line = json_encode($message, self::JSON);
        foreach (['more', 'timeline', 'queries', 'input'] as $detail) {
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

    /** @param int $left how much there is room for in all steps. The last ones get it, nearest to an error */
    private function moreOfStep(string $type, array $more, int &$left): array
    {
        if ($more === []) {
            return [];
        }
        // Who sends the addresses of a mail has chosen that, and masked they say nothing.
        $addresses = $type === 'mail' ? array_map(static fn (mixed $list): array => array_map(static fn (mixed $one): string => Utf8::cut((string) $one, 200), array_slice((array) $list, 0, 10)), array_intersect_key($more, self::ADDRESSES)) : [];
        $kept      = self::more(array_diff_key($more, $addresses), self::MAX_MORE_OF_STEP - ($addresses === [] ? 0 : 9 * 1024));
        $kept      = (object) ($addresses + (array) $kept);
        $length    = strlen(json_encode($kept, self::JSON));
        if ($length > min($left, self::MAX_MORE_OF_STEP)) {
            $this->dropped = true;

            return [];
        }
        $left -= $length;

        return (array) $kept === [] ? [] : ['more' => $kept];
    }

    private function time(array $data): int
    {
        $time = (int) $this->number($data, 'time', 0, PHP_INT_MAX);

        return $time >= 1_000_000_000_000 && $time <= 9_999_999_999_999 ? $time : (int) (microtime(true) * 1000);
    }

    private function app(array $app): array
    {
        $sdk     = $this->list($app, 'sdk');
        $commit  = $this->text($app, 'commit');
        $commit  = Commit::isHash($commit) ? $commit : '';
        $release = Utf8::cut($this->text($app, 'release'), 200) ?: $commit;

        return self::withoutEmpty([
            'release'     => $release,
            'commit'      => Commit::isHash($release) ? '' : $commit,   // one of them says it
            'environment' => Utf8::cut($this->text($app, 'environment'), 100),
            'host'        => Utf8::cut($this->text($app, 'host'), 100),
            'language'    => Utf8::cut($this->text($app, 'language'), 100),
            'framework'   => Utf8::cut($this->text($app, 'framework'), 100),
            'sdk'         => [
                'name'    => Utf8::cut($this->text($sdk, 'name'), 100) ?: 'unknown',
                'version' => Utf8::cut($this->text($sdk, 'version'), 100) ?: 'unknown',
            ],
        ]);
    }

    private static function withoutQuery(string $path): string
    {
        return substr($path, 0, strcspn($path, '?#'));
    }

    /** A number is an id, also when it happens to pass for a card. Other text can be an e-mail address. */
    private static function user(string $id): string
    {
        return preg_match('/^\d{1,20}$/D', $id) === 1 ? $id : Mask::text($id, 200);
    }

    /** How the work ended. */
    private function result(string $kind, array $data, bool $hasErrors): array
    {
        $outcome = $data['outcome'] ?? '';
        if ($outcome === 'skipped' && ($kind === 'job' || $kind === 'cron')) {
            return ['outcome' => 'skipped', 'ms' => 0];
        }
        $result = ['outcome' => $outcome, 'ms' => $this->number($data, 'ms', 0, self::MAX_MS)];
        if ($kind === 'request') {
            $result['status'] = (int) $this->number($data, 'status', 100, 599, $hasErrors ? 500 : 200);
            $hasErrors        = $result['status'] >= 500;   // a page can report an error and still be served
        }
        if ($outcome !== 'ok' && $outcome !== 'failed') {
            $result['outcome'] = $hasErrors ? 'failed' : 'ok';
        }

        return $result;
    }

    private static function hasFailure(array $errors): bool
    {
        foreach ($errors as $error) {
            if (! str_starts_with($error['class'], self::LOGGED)) {
                return true;
            }
        }

        return false;
    }

    private static function input(array $input): ?object
    {
        return self::fitting($input, self::MAX_INPUT, 1000);
    }

    /** What the application has chosen to send besides, which can be personal. Secrets are masked in it as everywhere. */
    private static function more(array $more, int $limit): ?object
    {
        return self::fitting($more, $limit, $limit);
    }

    private static function fitting(array $values, int $limit, int $text): ?object
    {
        // Escaping can make text up to 6 times as long, so what is kept is only known to fit afterwards.
        for ($bytes = intdiv($limit * 7, 8); $values !== [] && $bytes > intdiv($limit, 16); $bytes = intdiv($bytes, 2)) {
            $kept = (object) Mask::input($values, $bytes, $text);   // an object, also when it was sent as a list
            if (strlen(json_encode($kept, self::JSON)) <= $limit) {
                return $kept;
            }
        }

        return null;
    }

    private function facts(array $facts): ?object
    {
        $kept = [];
        foreach ($facts as $name => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            if ($name === '' || ! is_scalar($value) || (is_float($value) && ! is_finite($value)) || count($kept) === self::MAX_FACTS) {
                $this->dropped = true;
            } else {
                $kept[$name] = $value;
            }
        }
        $cut = [];
        foreach (Mask::input($kept, PHP_INT_MAX) as $name => $value) {
            $cut[Utf8::cut((string) $name, 50)] = is_string($value) ? Utf8::cut($value, 200) : $value;
        }

        return $cut === [] ? null : (object) $cut;
    }

    private function errors(mixed $errors): array
    {
        if (! is_array($errors) || isset($errors['class']) || isset($errors['message'])) {
            $errors = [$errors];   // one error, not in a list
        }

        $kept = array_map($this->error(...), $this->first($errors, self::MAX_ERRORS));
        unset($kept[0]['cause']);   // there is none before it

        return $kept;
    }

    private function error(mixed $error): array
    {
        if (! is_array($error)) {
            $error = ['message' => $error];
            $this->dropped = true;
        }

        return self::withoutEmpty([
            'class'   => Utf8::cut($this->text($error, 'class'), 300) ?: 'Error',
            'message' => Mask::text($this->text($error, 'message'), 2000),
            'frames'  => array_map($this->frame(...), $this->first($this->list($error, 'frames'), self::MAX_FRAMES)),
            'cause'   => ($error['cause'] ?? false) === true,
        ]);
    }

    private function frame(mixed $frame): array|object
    {
        $frame = $this->arrayOf($frame);
        $kept  = self::withoutEmpty([
            'file'     => Utf8::cut($this->text($frame, 'file'), 1000),
            'line'     => (int) $this->number($frame, 'line', 0, self::MAX_COUNT),
            'column'   => (int) $this->number($frame, 'column', 0, self::MAX_COUNT),
            'function' => Utf8::cut($this->text($frame, 'function'), 300),
            'in_app'   => ($frame['in_app'] ?? false) === true,
        ]) + $this->code($frame);

        return $kept === [] ? (object) [] : $kept;
    }

    private function code(array $frame): array
    {
        $code = $this->text($frame, 'code');
        if (trim(substr($code, 0, self::MAX_CODE)) === '') {
            return [];
        }

        return ['code' => Mask::code($code, self::MAX_CODE), 'code_from' => (int) $this->number($frame, 'code_from', 1, self::MAX_COUNT, 1)];
    }

    /** Of too many queries and steps the last are kept: they are the nearest to the error. */
    private function queries(array $queries): array
    {
        $left = self::MAX_MASKED;
        $kept = [];
        foreach (array_reverse($this->last($queries, self::MAX_QUERIES)) as $query) {
            $query = $this->arrayOf($query);
            // Kept whatever is wrong with it: the timeline points to queries by their place.
            $kept[] = [
                'sql' => $this->masked($query, 'sql', 2000, $left) ?: '?',
                'n'   => (int) $this->number($query, 'n', 1, self::MAX_COUNT),
                'ms'  => $this->number($query, 'ms', 0, self::MAX_MS),
            ] + self::withoutEmpty([
                'file'       => $file = Utf8::cut($this->text($query, 'file'), 1000),
                'line'       => $file === '' ? 0 : (int) $this->number($query, 'line', 0, self::MAX_COUNT),
                'connection' => Utf8::cut($this->text($query, 'connection'), 200),
            ]);
        }

        return array_reverse($kept);
    }

    /** @param int $skipped how many queries before the first one that is sent */
    private function timeline(array $steps, int $skipped, int $queries, int $errors): array
    {
        // One notification stands for many receivers, and long log lines after it must not push it out. Nor do many events push out the log.
        $left = ['notification' => self::MAX_MASKED, 'event' => self::MAX_MASKED, 'cache' => self::MAX_MASKED, 'other' => self::MAX_MASKED];
        $more = self::MAX_MORE_OF_STEPS;
        $kept = [];
        foreach (array_reverse($this->last($steps, self::MAX_STEPS)) as $step) {
            $step  = $this->arrayOf($step);
            $type  = Utf8::cut($this->text($step, 'type'), 50);
            $entry = ['type' => $type, 'at' => $this->number($step, 'at', -self::MAX_MS, self::MAX_MS)];
            if (($ms = $this->number($step, 'ms', 0, self::MAX_MS)) > 0) {
                $entry['ms'] = $ms;
            }
            if ($type === 'query' || $type === 'error') {
                $entry['ref'] = (int) $this->number($step, 'ref', -1, self::MAX_COUNT, -1) - ($type === 'query' ? $skipped : 0);
                $isUsable     = $entry['ref'] >= 0 && $entry['ref'] < ($type === 'query' ? $queries : $errors);
            } else {
                $text     = $this->masked($step, 'text', 1000, $left[isset($left[$type]) ? $type : 'other']);
                $isUsable = $type !== '' && $text !== null;
                $entry   += (string) $text === '' ? [] : ['text' => $text];
            }
            if ($isUsable) {
                $kept[] = $entry + $this->moreOfStep($type, $this->list($step, 'more'), $more);
            } else {
                $this->dropped = true;
            }
        }

        return array_reverse($kept);
    }

    /** Masked text, or null when $left, the bytes that may still be masked, is used up. */
    private function masked(array $from, string $field, int $limit, int &$left): ?string
    {
        if ($left <= 0) {
            $this->dropped = true;

            return null;
        }
        $text = $this->text($from, $field);
        $left -= min(strlen($text), $limit);

        return Mask::text($text, $limit);
    }

    private function last(array $list, int $limit): array
    {
        $this->dropped = $this->dropped || count($list) > $limit;

        return array_slice(array_values($list), -$limit);
    }

    private function first(array $list, int $limit): array
    {
        $this->dropped = $this->dropped || count($list) > $limit;

        return array_slice(array_values($list), 0, $limit);
    }

    /** The readers below take one field. A value of the wrong type is left out, and the rest is kept. */
    private function text(array $from, string $field): string
    {
        $value = $from[$field] ?? '';
        try {
            if (is_scalar($value) || $value instanceof Stringable) {
                return (string) $value;
            }
        } catch (Throwable) {
            // Its __toString() failed.
        }
        $this->dropped = true;

        return '';
    }

    private function list(array $from, string $field): array
    {
        return $this->arrayOf($from[$field] ?? []);
    }

    private function arrayOf(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        $this->dropped = true;

        return [];
    }

    private function number(array $from, string $field, int $min, int $max, int $default = 0): int|float
    {
        $value = $from[$field] ?? $default;
        if (! is_numeric($value) || is_nan((float) $value)) {
            $this->dropped = true;
            $value = $default;
        }
        $value += 0;   // a number in text becomes a number

        return max($min, min($max, is_float($value) ? round($value, 2) : $value));
    }

    /** The format has no empty values: a field without one is left out. A number stays, except where 0 says "not known". */
    private static function withoutEmpty(array $fields): array
    {
        return array_filter($fields, static fn (mixed $value, string $field): bool => $value !== null && $value !== '' && $value !== [] && $value !== false
            && ! ($value === 0 && ($field === 'line' || $field === 'column')), ARRAY_FILTER_USE_BOTH);
    }
}
