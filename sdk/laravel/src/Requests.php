<?php

namespace Lens\Laravel;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\Request;
use Lens\Mask;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** Follows one HTTP request at a time. Its message is written after its response was sent. */
final class Requests
{
    private const METHODS = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];

    private ?Work $work = null;
    private ?Request $request = null;

    /** Set when the request is finished. */
    private ?float $ms = null;
    private int $status = 500;
    private float $memoryMb = 0;
    private ?Response $response = null;

    /** @param list<string> $ignorePaths */
    public function __construct(private readonly Recorder $recorder, private readonly array $ignorePaths, private readonly bool $countGuests = true) {}

    /** For a process that serves one request. Providers run queries before the request is known. */
    public function open(): void
    {
        $this->work = $this->recorder->begin(startedAt: $_SERVER['REQUEST_TIME_FLOAT'] ?? null);
    }

    /** @return bool false when the application sends this request to itself during another: it is part of that one */
    public function start(Request $request): bool
    {
        if ($this->request !== null && $this->ms === null) {
            return false;
        }
        $this->flush();   // of a request that Laravel did not terminate
        $this->work ??= $this->recorder->begin(startedAt: $request->server('REQUEST_TIME_FLOAT'));
        $this->follow($request);

        return true;
    }

    private function follow(Request $request): void
    {
        $this->request = $request;
        // Not at the end: the jobs that it dispatches get it too.
        $this->work->about['trace'] = self::sentTrace($request) ?? $this->work->about['trace'];
    }

    /** Of the request that is answered now. Null outside of one. */
    public function trace(): ?string
    {
        return $this->request === null ? null : $this->work?->about['trace'];
    }

    /** @param ?Response $response null when an exception came through instead */
    public function finish(?Response $response): void
    {
        $this->measure();
        $this->status = $response?->getStatusCode() ?? 500;
        $this->response = $response;

        // For Laravel before 12.24, see dontReportWhen() in LensServiceProvider: here at least the one that ended the
        // request. A later Laravel has shown it already, unless the application silenced it.
        $e = $response->exception ?? null;
        if ($this->status >= 500 && $e instanceof Throwable && method_exists($e, 'report') && ! $e instanceof ShouldntReport
            && ! method_exists(app(ExceptionHandler::class), 'dontReportWhen')) {
            $this->recorder->error($e);
        }
    }

    private function measure(): void
    {
        $this->ms       = (microtime(true) - $this->work->startedAt) * 1000;
        $this->memoryMb = round(memory_get_peak_usage(true) / 1024 / 1024, 1);
    }

    /** After the response was sent. */
    public function flush(): void
    {
        if ($this->ms === null) {
            return;
        }
        [$work, $request, $ms, $status, $memoryMb, $response] = [$this->work, $this->request, $this->ms, $this->status, $this->memoryMb, $this->response];
        // First, so that the next request starts empty whatever happens here.
        $this->work = $this->request = $this->ms = $this->response = null;
        $this->recorder->end($work);
        memory_reset_peak_usage();   // a process can serve many, and each has its own peak

        if (! $request->is(...$this->ignorePaths)) {
            $secrets = self::secrets($request);
            $work->about['facts'] = ($work->about['facts'] ?? []) + self::action($request) + ['memory_mb' => $memoryMb]
                + UserAgent::facts($request->userAgent());
            $this->recorder->put(['kind' => 'request', 'ms' => $ms, 'status' => $status]
                + ['user' => self::user() ?? ($this->countGuests ? self::guest($request) : null)] + self::describe($request, $secrets) + self::withoutSecrets($work->toArray() + ['more' => $this->recorder->more->ofRequest($request, $response)], $secrets));
        }
    }

    /** The end of a process that serves one request. */
    public function shutdown(): void
    {
        if ($this->work !== null && $this->ms === null) {
            // It ended early: exit(), dd(), a fatal error, or an error before the first middleware.
            if ($this->request === null) {
                $this->follow(Request::capture());
            }
            $this->measure();
            $this->status = http_response_code() ?: 500;
        }
        $this->flush();
    }

    private static function describe(Request $request, array $secrets): array
    {
        $method = $request->getMethod();
        $route  = $request->route();

        return [
            // Messages are counted by name: without a route, neither the path nor a made-up method may be in it.
            'name'  => $route !== null
                ? $method . ' /' . ltrim($route->uri(), '/')
                : (in_array($method, self::METHODS, true) ? $method : 'OTHER') . ' (no route)',
            'path'  => str_replace($secrets, Mask::MASKED, '/' . ltrim($request->decodedPath(), '/')),
            'input' => $request->input(),
        ];
    }

    /** Nothing for a closure. */
    private static function action(Request $request): array
    {
        $action = $request->route()?->getActionName();

        return is_string($action) && $action !== 'Closure' ? ['action' => $action] : [];
    }

    /** @return list<string> the parameters that are secret by their name or their column: /reset/{token}, /leave/{user:remember_token} */
    private static function secrets(Request $request): array
    {
        $route      = $request->route();
        $parameters = $route !== null && $route->hasParameters() ? $route->originalParameters() : [];
        $secrets    = [];
        foreach ($parameters as $name => $value) {
            $names = array_fill_keys([$name, $route->bindingFieldFor($name) ?? $name], $value);
            if (is_string($value) && $value !== '' && in_array(Mask::MASKED, Mask::input($names, 1000), true)) {
                $secrets[] = $value;
            }
        }

        return $secrets;
    }

    /** "No query results for model [User] <token>": the same values in the texts of errors and steps. */
    private static function withoutSecrets(array $work, array $secrets): array
    {
        // A short one is no secret, and would be found inside other words and numbers.
        $secrets = array_filter($secrets, static fn (string $secret): bool => strlen($secret) >= 8);
        foreach (['errors' => 'message', 'timeline' => 'text'] as $list => $text) {
            foreach ($work[$list] as $i => $entry) {
                if (isset($entry[$text])) {
                    $work[$list][$i][$text] = str_replace($secrets, Mask::MASKED, $entry[$text]);
                }
                if (($entry['more'] ?? []) !== []) {
                    $work[$list][$i]['more'] = self::without($secrets, $entry['more']);
                }
            }
        }

        $work['more'] = self::without($secrets, $work['more']);

        return $work;
    }

    private static function without(array $secrets, array $values): array
    {
        array_walk_recursive($values, static function (mixed &$value) use ($secrets): void {
            $value = is_string($value) ? str_replace($secrets, Mask::MASKED, $value) : $value;
        });

        return $values;
    }

    /** The id the caller sent, so that a browser error and its request belong together. */
    private static function sentTrace(Request $request): ?string
    {
        $traceparent = '/^(?!ff)[0-9a-f]{2}-(?!0{32})([0-9a-f]{32})-(?!0{16})[0-9a-f]{16}-[0-9a-f]{2}(?:-|$)/D';
        $sentry      = '/^(?!0{32})([0-9a-f]{32})-[0-9a-f]{16}(?:-[01]?)?$/D';

        return preg_match($traceparent, trim((string) $request->header('traceparent')), $match) === 1
            || preg_match($sentry, trim((string) $request->header('sentry-trace')), $match) === 1
            ? $match[1] : null;
    }

    /**
     * The same for each request of a visitor who is not signed in, so that an error says how many people it hits. It is a
     * hash of the address with the key of the application: nobody else can find the address with it.
     */
    private static function guest(Request $request): ?string
    {
        [$address, $key] = [$request->ip(), config('app.key')];

        return is_string($address) && is_string($key) && $key !== '' ? 'guest:' . substr(hash_hmac('sha256', $address, $key), 0, 16) : null;
    }

    /** Only a user the application has loaded already: asking for another one would be a query. */
    private static function user(): mixed
    {
        $id = null;
        Recorder::safely(static function () use (&$id): void {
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
