<?php

namespace DevSarto\TelescopeLens\Services\Issues\Capture;

use DevSarto\TelescopeLens\Services\Privacy\Redactor;
use DevSarto\TelescopeLens\Services\Transport\Spool;

/**
 * Catches what no exception handler sees: a fatal error, an exhausted memory
 * limit, a request killed by the time limit.
 *
 * PHP still runs shutdown functions after those. By then there may be almost no
 * memory and no time, so this does as little as possible: everything it needs is
 * resolved when it is registered, a block of memory is held back and released
 * first, and the event goes straight to a file in the spool — no database, no
 * network, no source parsing. The scheduler or the next healthy request
 * delivers it.
 */
class ShutdownCapture
{
    private const FATAL = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

    private ?string $reserved;

    private bool $done = false;

    /** The capture of the application currently running; one shutdown function serves the process. */
    private static ?self $current = null;

    private static bool $registered = false;

    /** @param array{app: string, environment: string, release: \DevSarto\TelescopeLens\Services\ReleaseResolver, hostname: ?string, base: string, laravel: string, scrub: bool} $static */
    public function __construct(
        private readonly Spool    $spool,
        private readonly Scope    $scope,
        private readonly Redactor $redactor,
        private readonly array    $static,
        int $reserveKb = 256,
    ) {
        $this->reserved = str_repeat('x', max(16, $reserveKb) * 1024);
    }

    public function register(): void
    {
        // Test suites build hundreds of applications in one process: the shutdown function is
        // registered once and looks up whichever capture is current, so none of them is kept alive.
        static::$current = $this;

        if (! static::$registered) {
            static::$registered = true;
            register_shutdown_function(static fn () => static::$current?->handle(error_get_last()));
        }
    }

    public static function fatalSeen(): bool
    {
        return (static::$current?->done ?? false)
            || ((error_get_last()['type'] ?? 0) & self::FATAL) !== 0;
    }

    /** @param array{type: int, message: string, file: string, line: int}|null $error */
    public function handle(?array $error): ?array
    {
        if ($this->done || $error === null || (($error['type'] ?? 0) & self::FATAL) === 0) {
            return null;
        }

        $this->done     = true;
        $this->reserved = null;   // give the memory back before doing anything else

        try {
            $event = $this->event($error);
            $this->spool->write($event);

            return $event;
        } catch (\Throwable) {
            return null;
        }
    }

    private function event(array $error): array
    {
        $raw     = (string) ($error['message'] ?? '');
        // The first line only: PHP appends a stack trace with absolute paths to some messages.
        $message = substr((string) strtok($raw, "\n"), 0, 2000);
        $class   = match (true) {
            str_contains($raw, 'Allowed memory size')    => 'PHP\\OutOfMemoryError',
            str_contains($raw, 'Maximum execution time') => 'PHP\\TimeLimitExceeded',
            default                                      => 'PHP\\FatalError',
        };

        $file = str_replace('\\', '/', (string) ($error['file'] ?? ''));
        $base = rtrim($this->static['base'], '/') . '/';
        if ($base !== '/' && str_starts_with($file, $base)) {
            $file = substr($file, strlen($base));
        }
        $line = (int) ($error['line'] ?? 0);

        [$culprit, $request, $runtime] = $this->running();

        // Where the limit happened to run out is arbitrary, so those group by what was
        // running. A real fatal error groups by where it is and what it says.
        $key = $class === 'PHP\\FatalError'
            ? $file . "\n" . preg_replace('/\d+/', '<n>', $message)
            : (string) $culprit;

        if ($this->static['scrub']) {
            $message = $this->redactor->mask($message);
        }

        return [
            'id'           => $this->uuid(),
            '_lens_local' => $this->static['local'] ?? true,
            '_lens_forward' => $this->static['forward'] ?? false,
            'type'         => 'fatal',
            'level'        => 'fatal',
            'handled'      => false,
            'class'        => $class,
            'message'      => $message,
            'fingerprint'  => sha1($class . "\n" . $key),
            'frames'       => $file === '' ? [] : [[
                'file' => $file, 'line' => $line ?: null, 'in_app' => ! str_starts_with($file, 'vendor/'), 'symbol' => null,
            ]],
            'file'         => $file ?: null,
            'line'         => $line ?: null,
            'line_preview' => [],
            'chain'        => [],
            'context'      => ['memory_peak_mb' => round(memory_get_peak_usage(true) / 1048576, 1), 'memory_limit' => ini_get('memory_limit'), 'time_limit' => ini_get('max_execution_time')],
            'app'          => '',
            'environment'  => $this->static['environment'],
            'release'      => $this->release(),
            'occurred_at'  => date('Y-m-d H:i:s'),
            'culprit'      => $culprit,
            'request'      => $request,
            'hostname'     => $this->static['hostname'],
            'user_key'     => null,
            'entry_uuid'   => null,
            'batch_id'     => null,
            'tags'         => array_filter($this->scope->getTags() + [
                'runtime' => $runtime,
                'level'   => 'fatal',
                'handled' => 'no',
                'server'  => $this->static['hostname'],
                'php'     => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
                'laravel' => $this->static['laravel'],
            ]),
            'breadcrumbs'  => $this->static['scrub'] ? [] : $this->scope->getBreadcrumbs(),
        ];
    }

    /** @return array{0: ?string, 1: ?array, 2: string} Culprit, request and runtime, from what PHP itself knows. */
    private function running(): array
    {
        $scoped = $this->scope->getRuntime();

        if (isset($scoped['job'])) {
            return [substr($scoped['job'], 0, 255), null, 'queue'];
        }

        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
            $command = (string) ($scoped['command'] ?? $_SERVER['argv'][1] ?? '');

            return [$command !== '' && $command[0] !== '-' ? substr('artisan ' . $command, 0, 255) : null, null, 'console'];
        }

        $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $path   = (string) strtok((string) ($_SERVER['REQUEST_URI'] ?? '/'), '?');

        return [
            substr($method . ' ' . $path, 0, 255),
            ['method' => $method, 'uri' => substr($path, 0, 500), 'status' => 500, 'action' => null,
             'user_agent' => isset($_SERVER['HTTP_USER_AGENT']) ? substr((string) $_SERVER['HTTP_USER_AGENT'], 0, 200) : null],
            'http',
        ];
    }

    private function release(): ?string
    {
        try {
            return $this->static['release']->current();
        } catch (\Throwable) {
            return null;
        }
    }

    private function uuid(): string
    {
        $b    = random_bytes(16);
        $b[6] = chr(ord($b[6]) & 0x0f | 0x40);
        $b[8] = chr(ord($b[8]) & 0x3f | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
