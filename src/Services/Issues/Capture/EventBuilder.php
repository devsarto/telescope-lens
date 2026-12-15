<?php

namespace DevSarto\TelescopeLens\Services\Issues\Capture;

use Carbon\Carbon;
use DevSarto\TelescopeLens\Services\Issues\IssueFingerprinter;
use DevSarto\TelescopeLens\Services\ReleaseResolver;
use Illuminate\Support\Str;
use Throwable;

/**
 * Builds the normalised event every part of the pipeline speaks: the recorder,
 * the spool, and the HTTP transport between an agent and a monitor.
 *
 * An event is a plain array, safe to JSON-encode:
 *
 *   id, type (exception | log | fatal | …), app, environment, release, occurred_at,
 *   level, handled, class, message, fingerprint,
 *   frames [{file, line, in_app, symbol}], file, line, line_preview, chain,
 *   culprit, request {method, uri, status, action}, hostname, user_key,
 *   tags {key: value}, context, breadcrumbs [{t, type, message, data}],
 *   entry_uuid, batch_id
 *
 * It is built where the application's source and runtime are (paths made
 * relative, frames named, fingerprint computed), so the side that stores it
 * needs nothing but a database.
 */
class EventBuilder
{
    public function __construct(
        private readonly IssueFingerprinter $fingerprinter,
        private readonly ReleaseResolver    $releases,
        private readonly Scope              $scope,
    ) {}

    /**
     * From a stored Telescope exception entry, enriched with the live exception when the
     * hook still has it.
     *
     * @param  object          $entry      Normalised entry (uuid, type, content, batch_id, created_at).
     * @param  array           $context    From batchContext(): culprit, user_key, request, hostname.
     * @param  Throwable|null  $exception  The live exception behind the entry.
     * @param  bool|null       $handled    Whether the application caught it; null = unknown.
     * @param  bool            $replay     True for history replayed from Telescope (backfill).
     */
    public function fromTelescopeEntry(object $entry, array $context, ?Throwable $exception = null, ?bool $handled = null, bool $replay = false): ?array
    {
        $content = $this->decode($entry->content ?? null);
        $class   = (string) ($content['class'] ?? '');
        if ($class === '') {
            return null;
        }

        $print = $this->fingerprinter->fingerprint($content, $exception?->getTrace());

        $event = $this->exceptionEvent($content, $print, $exception) + [
            'id'          => (string) ($entry->uuid ?? '') ?: (string) Str::uuid(),
            'occurred_at' => $this->timestamp($entry->created_at ?? null),
            'handled'     => $handled,
            'entry_uuid'  => (string) ($entry->uuid ?? '') ?: null,
            'batch_id'    => $entry->batch_id ?? null,
            'culprit'     => $context['culprit'] ?? null,
            'request'     => $context['request'] ?? null,
            'hostname'    => isset($content['hostname']) ? (string) $content['hostname'] : ($context['hostname'] ?? null),
            'user_key'    => $this->userKey($content) ?? ($context['user_key'] ?? null),
        ];

        return $this->complete($event, live: ! $replay);
    }

    /** From a live exception that Telescope did not (or will not) store. */
    public function fromThrowable(Throwable $e, ?bool $handled = null, ?string $at = null): array
    {
        $content = [
            'class'        => get_class($e),
            'message'      => $e->getMessage(),
            'file'         => $e->getFile(),
            'line'         => $e->getLine(),
            'trace'        => array_map(fn ($frame) => array_intersect_key($frame, ['file' => 1, 'line' => 1]), $e->getTrace()),
            'line_preview' => $this->linePreview($e->getFile(), $e->getLine()),
        ];

        $event = $this->exceptionEvent($content, $this->fingerprinter->fingerprint($content, $e->getTrace()), $e) + [
            'id'          => (string) Str::uuid(),
            'occurred_at' => $this->timestamp($at),
            'handled'     => $handled,
        ];

        return $this->complete($event, live: true);
    }

    /** From an error-level log line that carried no exception. */
    public function fromLog(string $level, string $message, array $context = [], ?string $at = null): array
    {
        $event = [
            'id'          => (string) Str::uuid(),
            'type'        => 'log',
            'level'       => $level,
            'handled'     => true,
            'class'       => 'log.' . $level,
            'message'     => mb_substr($message, 0, 2000),
            // Same wording with different numbers, ids or quoted values is the same problem.
            'fingerprint' => sha1("log\n{$level}\n" . $this->messageTemplate($message)),
            'frames'      => [],
            'occurred_at' => $this->timestamp($at),
            'context'     => $context === [] ? null : $this->boundedContext($context),
        ];

        return $this->complete($event, live: true);
    }

    /**
     * What was running, taken from the other entries of a Telescope batch.
     *
     * @return array{culprit: string|null, user_key: string|null, request: array|null, hostname: string|null}
     */
    public function batchContext(array $entries): array
    {
        $context = ['culprit' => null, 'user_key' => null, 'request' => null, 'hostname' => null];

        foreach ($entries as $entry) {
            if (! is_object($entry)) {
                continue;
            }
            $type = $entry->type ?? null;
            if (! in_array($type, ['request', 'job', 'command', 'schedule'], true)) {
                continue;
            }

            $c = $this->decode($entry->content ?? null);
            $context['user_key'] ??= $this->userKey($c);
            $context['hostname'] ??= isset($c['hostname']) ? (string) $c['hostname'] : null;

            if ($context['culprit'] !== null) {
                continue;
            }

            $culprit = match ($type) {
                'request'  => trim(($c['method'] ?? '') . ' ' . ($c['uri'] ?? '')),
                'job'      => (string) ($c['name'] ?? $c['displayName'] ?? $c['job'] ?? ''),
                'command'  => 'artisan ' . ($c['command'] ?? ''),
                'schedule' => 'schedule: ' . ($c['command'] ?? $c['description'] ?? ''),
            };

            if (trim($culprit) !== '') {
                $context['culprit'] = mb_substr($culprit, 0, 255);
            }

            if ($type === 'request') {
                $context['request'] = [
                    'method' => $c['method'] ?? null,
                    'uri'    => isset($c['uri']) ? mb_substr((string) $c['uri'], 0, 500) : null,
                    'status' => $c['response_status'] ?? null,
                    'action' => $c['controller_action'] ?? null,
                ];
            }
        }

        return $context;
    }

    // ─── Internals ───────────────────────────────────────────────────────────

    /** The parts of an event that come from the exception itself. */
    private function exceptionEvent(array $content, array $print, ?Throwable $exception = null): array
    {
        $frames = $print['frames'];

        // Where to look: the first frame in application code. A QueryException is thrown
        // inside the framework, but the line that matters is the one that ran the query.
        $where = $frames[0] ?? [];
        foreach ($frames as $frame) {
            if (! empty($frame['in_app']) && ! $this->fingerprinter->isCompiledView($frame['file'])) {
                $where = $frame;
                break;
            }
        }

        $preview = [];
        foreach ((array) ($content['line_preview'] ?? []) as $line => $code) {
            $preview[(int) $line] = mb_substr((string) $code, 0, 300);
        }

        return [
            'type'         => 'exception',
            'level'        => 'error',
            'class'        => mb_substr((string) $content['class'], 0, 255),
            'message'      => mb_substr((string) ($content['message'] ?? ''), 0, 2000),
            'fingerprint'  => $print['hash'],
            'frames'       => $frames,
            'file'         => mb_substr((string) ($where['file'] ?? ''), 0, 500) ?: null,
            'line'         => $where['line'] ?? null,
            'line_preview' => $preview,
            'chain'        => $exception ? $this->chain($exception) : [],
            'context'      => isset($content['context']) ? $this->boundedContext($content['context']) : null,
        ];
    }

    /** Adds what every event has: where and on what it ran, and what the scope collected. */
    private function complete(array $event, bool $live): array
    {
        $event += [
            'app'          => '',
            'environment'  => mb_substr((string) app()->environment(), 0, 50),
            // Replayed history ran on whatever was deployed then, not on today's release.
            'release'      => $live ? $this->releases->current() : null,
            'culprit'      => null,
            'request'      => null,
            'hostname'     => null,
            'user_key'     => null,
            'file'         => null,
            'line'         => null,
            'line_preview' => [],
            'chain'        => [],
            'context'      => null,
            'entry_uuid'   => null,
            'batch_id'     => null,
            'tags'         => [],
            'breadcrumbs'  => [],
        ];

        if (! $live) {
            return $event;
        }

        $runtime = $this->liveContext();

        $event['culprit']  ??= $runtime['culprit'];
        $event['request']  ??= $runtime['request'];
        if (is_array($event['request']) && is_array($runtime['request'])) {
            // The batch knows the request; the live request adds what Telescope does not keep.
            $event['request'] += ['user_agent' => $runtime['request']['user_agent'] ?? null];
            $event['request']['status'] ??= $runtime['request']['status'] ?? null;
        }
        $event['hostname'] ??= $runtime['hostname'];
        $event['user_key'] ??= $runtime['user_key'];

        if ($custom = $this->scope->getContext()) {
            $event['context'] = $this->boundedContext(['custom' => $custom] + (is_array($event['context']) ? $event['context'] : ($event['context'] !== null ? ['log' => $event['context']] : [])));
        }

        $tags = $runtime['tags'] + [
            'level'   => (string) $event['level'],
            'handled' => $event['handled'] === null ? null : ($event['handled'] ? 'yes' : 'no'),
            'status'  => isset($event['request']['status']) ? (string) $event['request']['status'] : null,
        ];
        // Tags the application set win over the ones the package derives.
        $event['tags'] = array_slice(array_filter($this->scope->getTags() + $tags, fn ($v) => $v !== null && $v !== ''), 0, 30, true);

        if (config('telescope-lens.issues.breadcrumbs.enabled', true)) {
            $event['breadcrumbs'] = $this->scope->getBreadcrumbs();
        }

        return $event;
    }

    /**
     * What is running right now. Telescope's production filter keeps an exception but drops
     * the request or command entry unless that failed too, so the batch often cannot say.
     *
     * @return array{culprit: string|null, request: array|null, hostname: string|null, user_key: string|null, tags: array<string, string|null>}
     */
    private function liveContext(): array
    {
        $out = ['culprit' => null, 'request' => null, 'hostname' => gethostname() ?: null, 'user_key' => null, 'tags' => []];

        try {
            $scoped = $this->scope->getRuntime();
            $tags   = [
                'server'  => $out['hostname'],
                'php'     => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
                'laravel' => implode('.', array_slice(explode('.', app()->version()), 0, 2)),
            ];

            if (isset($scoped['job'])) {
                $out['culprit'] = mb_substr($scoped['job'], 0, 255);
                $tags += ['runtime' => 'queue', 'job' => class_basename($scoped['job']), 'queue' => $scoped['queue'] ?? null];
            } elseif (app()->runningInConsole()) {
                $command = (string) ($scoped['command'] ?? $_SERVER['argv'][1] ?? '');
                if ($command !== '' && ! str_starts_with($command, '-')) {
                    $out['culprit'] = mb_substr('artisan ' . $command, 0, 255);
                    $tags['command'] = $command;
                }
                $tags['runtime'] = 'console';
            } else {
                $request = request();
                $method  = (string) $request->method();
                $path    = '/' . ltrim((string) $request->path(), '/');
                $route   = $request->route();

                $out['culprit'] = mb_substr(trim($method . ' ' . $path), 0, 255);
                $out['request'] = [
                    'method' => $method,
                    'uri'    => mb_substr($path, 0, 500),
                    'status' => isset($scoped['status']) ? (int) $scoped['status'] : null,
                    'action' => $route?->getActionName(),
                ];

                $agent = (string) $request->userAgent();
                $out['request']['user_agent'] = $agent !== '' ? mb_substr($agent, 0, 200) : null;
                $tags += [
                    'runtime' => 'http',
                    'method'  => $method,
                    'route'   => $route ? ($route->getName() ?: '/' . ltrim((string) $route->uri(), '/')) : null,
                    'browser' => UserAgent::browser($agent),
                    'os'      => UserAgent::os($agent),
                ];

                $out['user_key'] = $this->liveUserKey($request);
            }

            $out['tags'] = $tags;
        } catch (Throwable) {
            // No request bound (early boot): the event simply carries less.
        }

        return $out;
    }

    private function liveUserKey($request): ?string
    {
        try {
            // Only a user that is already resolved: asking for one now could run a query, and
            // the reason we are here may be that the database is down.
            $id = auth()->hasUser() ? auth()->id() : null;
            if (is_scalar($id) && (string) $id !== '') {
                return mb_substr((string) $id, 0, 100);
            }
        } catch (Throwable) {
            // Auth not usable here (no session, guard misconfigured).
        }

        // A guest is still a person hitting the error. The address is hashed with the app key.
        if (config('telescope-lens.issues.count_guests', true) && ($ip = $request->ip())) {
            return 'guest:' . substr(hash_hmac('sha256', (string) $ip, (string) config('app.key', 'telescope-lens')), 0, 16);
        }

        return null;
    }

    /** @return list<array{class: string, message: string, file: string, line: int}> */
    private function chain(Throwable $e): array
    {
        $chain = [];
        while (($e = $e->getPrevious()) !== null && count($chain) < 5) {
            $chain[] = [
                'class'   => get_class($e),
                'message' => mb_substr($e->getMessage(), 0, 500),
                'file'    => $this->fingerprinter->relativePath($e->getFile()),
                'line'    => $e->getLine(),
            ];
        }

        return $chain;
    }

    /** @return array<int, string> Ten lines either side of the throw site, as Telescope captures them. */
    private function linePreview(string $file, int $line): array
    {
        if ($line < 1 || ! is_file($file) || ! is_readable($file) || filesize($file) > 2_000_000) {
            return [];
        }

        $lines = @file($file, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            return [];
        }

        $preview = [];
        for ($n = max(1, $line - 10); $n <= min(count($lines), $line + 9); $n++) {
            $preview[$n] = mb_substr($lines[$n - 1], 0, 300);
        }

        return $preview;
    }

    /** Context is free-form; keep what fits in a few kilobytes. */
    private function boundedContext(mixed $context): mixed
    {
        $encoded = json_encode($context, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);

        if ($encoded === false) {
            return null;
        }

        return strlen($encoded) > 4000 ? mb_substr($encoded, 0, 4000) . '…' : json_decode($encoded, true);
    }

    /** "Order 4812 failed for a@b.c" and "Order 77 failed for x@y.z" → one template. */
    private function messageTemplate(string $message): string
    {
        $message = mb_substr($message, 0, 500);
        $message = preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', '<uuid>', $message) ?? $message;
        $message = preg_replace('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', '<email>', $message) ?? $message;
        $message = preg_replace('/"[^"]*"|\'[^\']*\'/', '<str>', $message) ?? $message;
        $message = preg_replace('/\b[0-9a-f]{12,}\b/i', '<hex>', $message) ?? $message;
        $message = preg_replace('/\d+/', '<n>', $message) ?? $message;

        return trim(preg_replace('/\s+/', ' ', $message) ?? $message);
    }

    private function userKey(array $content): ?string
    {
        $id = $content['user']['id'] ?? null;

        return is_scalar($id) && (string) $id !== '' ? mb_substr((string) $id, 0, 100) : null;
    }

    private function decode(mixed $content): array
    {
        if (is_array($content)) {
            return $content;
        }

        // Entry content is not always a JSON object (a scalar or a double-encoded
        // string is possible), so anything that does not decode to an array is empty.
        $decoded = is_string($content) ? json_decode($content, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    private function timestamp(mixed $value): string
    {
        try {
            return $value ? Carbon::parse($value)->toDateTimeString() : now()->toDateTimeString();
        } catch (Throwable) {
            return now()->toDateTimeString();
        }
    }
}
