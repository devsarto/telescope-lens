<?php

namespace Lens\Laravel;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Lens\Inbox;
use Lens\Message;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Follows one request at a time and puts one message in the inbox after its response was sent.
 * An error outside a request is a message of its own, written at once.
 */
final class Recorder
{
    private const SDK = ['name' => 'lens-laravel', 'version' => '2.0.0-dev'];

    private const METHODS = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];

    /** What happened so far. Null: no request is running, and nothing is kept. */
    private ?Work $work = null;
    private ?Request $request = null;

    /** Set when the request is finished. */
    private ?float $ms = null;
    private int $status = 500;

    /** @param list<string> $ignorePaths */
    public function __construct(
        private readonly Inbox $inbox,
        private readonly Errors $errors,
        private readonly array $ignorePaths,
    ) {}

    /** Monitoring never becomes the application's problem. */
    public static function safely(Closure $work): void
    {
        try {
            $work();
        } catch (Throwable) {
        }
    }

    /** Keeps what happens from now on, before the request itself is known: providers run queries too. */
    public function open(): void
    {
        $this->work ??= new Work;
    }

    /** @return bool false when the application sends this request to itself during another: it is part of that one */
    public function start(Request $request): bool
    {
        if ($this->request !== null && $this->ms === null) {
            return false;
        }
        $this->flush();   // of a request that Laravel did not terminate
        $this->open();
        $this->request = $request;

        return true;
    }

    /** @param ?Response $response null when an exception came through instead */
    public function finish(?Response $response): void
    {
        $this->ms     = (microtime(true) - self::startOf($this->request)) * 1000;
        $this->status = $response?->getStatusCode() ?? 500;

        // Laravel lets an exception with a report() method report itself, and tells nobody else.
        $e = $response->exception ?? null;
        if ($this->status >= 500 && $e instanceof Throwable && method_exists($e, 'report')) {
            $this->error($e);
        }
    }

    public function query(QueryExecuted $event): void
    {
        $this->work?->query($event->sql, (float) $event->time, $event->connection->getDriverName());
    }

    public function log(MessageLogged $event): void
    {
        // Laravel logs what it reports: that one is in the timeline as an error.
        $e = $event->context['exception'] ?? null;
        if ($this->work !== null && ! ($e instanceof Throwable && $this->errors->knows($e))) {
            $this->work->step('log', $event->level . ': ' . $event->message);
        }
    }

    public function http(ResponseReceived|ConnectionFailed $event): void
    {
        if ($this->work === null) {
            return;
        }
        $response = $event instanceof ResponseReceived ? $event->response : null;
        $url      = $event->request->url();
        $this->work->step(
            'http',
            $event->request->method() . ' ' . substr($url, 0, strcspn($url, '?#')) . ' ' . ($response?->status() ?? 'failed'),
            (float) $response?->transferStats?->getTransferTime() * 1000,
        );
    }

    public function error(Throwable $e): void
    {
        $errors = $this->errors->read($e);
        if ($errors === []) {
            return;
        }
        if ($this->work !== null) {
            $this->work->errors($errors);
        } else {
            $this->put(['kind' => 'error', 'errors' => $errors]);
        }
    }

    /** After the response was sent. */
    public function flush(): void
    {
        if ($this->ms === null) {
            return;
        }
        [$work, $request, $ms, $status] = [$this->work, $this->request, $this->ms, $this->status];
        // First, so that nothing done here is recorded, and the next request starts empty whatever happens.
        $this->work = $this->request = $this->ms = null;

        if (! $request->is(...$this->ignorePaths)) {
            $this->put(['kind' => 'request', 'ms' => $ms, 'status' => $status] + self::describe($request) + $work->toArray(self::startOf($request)));
        }
    }

    /** The end of a process that serves one request. */
    public function shutdown(): void
    {
        if ($this->work === null) {
            return;
        }
        // It ended early: exit(), dd(), a fatal error, or an error before the first middleware.
        $this->request ??= Request::capture();
        if ($this->ms === null) {
            $this->ms     = (microtime(true) - self::startOf($this->request)) * 1000;
            $this->status = http_response_code() ?: 500;
        }
        $this->flush();
    }

    private function put(array $data): void
    {
        $data['app'] = ['environment' => app()->environment(), 'sdk' => self::SDK];
        $this->inbox->put(Message::line($data), ($data['errors'] ?? []) !== []);
    }

    private static function startOf(Request $request): float
    {
        return (float) ($request->server('REQUEST_TIME_FLOAT') ?? microtime(true));
    }

    private static function describe(Request $request): array
    {
        $method = $request->getMethod();
        $route  = $request->route();

        return [
            'time'  => (int) (self::startOf($request) * 1000),
            'trace' => self::trace($request),
            // Messages are counted by name: without a route, neither the path nor a made-up method may be in it.
            'name'  => $route !== null
                ? $method . ' /' . ltrim($route->uri(), '/')
                : (in_array($method, self::METHODS, true) ? $method : 'OTHER') . ' (no route)',
            'path'  => '/' . ltrim($request->path(), '/'),
            'user'  => self::user(),
            'input' => $request->input(),
        ];
    }

    /** The id the caller sent, so that a browser error and its request belong together. */
    private static function trace(Request $request): string
    {
        $traceparent = '/^(?!ff)[0-9a-f]{2}-(?!0{32})([0-9a-f]{32})-(?!0{16})[0-9a-f]{16}-[0-9a-f]{2}(?:-|$)/D';
        $sentry      = '/^(?!0{32})([0-9a-f]{32})-[0-9a-f]{16}(?:-[01]?)?$/D';

        return preg_match($traceparent, trim((string) $request->header('traceparent')), $match) === 1
            || preg_match($sentry, trim((string) $request->header('sentry-trace')), $match) === 1
            ? $match[1] : bin2hex(random_bytes(16));
    }

    /** Only a user the application has loaded already: asking for another one would be a query. */
    private static function user(): mixed
    {
        $id = null;
        self::safely(static function () use (&$id): void {
            // Not a property: Octane gives every request its own application.
            $app = app();
            if ($app->resolved('auth') && $app['auth']->hasResolvedGuards()) {
                $guard = $app['auth']->guard();
                $id    = method_exists($guard, 'hasUser') && $guard->hasUser() ? $guard->user()->getAuthIdentifier() : null;
            }
        });

        return $id;
    }
}
