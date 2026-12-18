<?php

namespace DevSarto\TelescopeLens;

use Closure;
use DevSarto\TelescopeLens\Services\Issues\Capture\Capturer;
use DevSarto\TelescopeLens\Services\Issues\Capture\Scope;
use DevSarto\TelescopeLens\Services\Tracing\Span;
use Throwable;

/**
 * Package-level constants and extension hooks.
 */
class TelescopeLens
{
    /** Single source of truth for the package version (About command, MCP handshake, UI). */
    public const VERSION = '1.3.0';

    /** @var (Closure(array $content, string $default): ?string)|null */
    protected static ?Closure $fingerprintResolver = null;

    /**
     * Override how exceptions are grouped into issues.
     *
     * The callback receives the decoded Telescope exception content and the
     * default fingerprint. Return a string to use as the grouping key, or null
     * to keep the default.
     */
    public static function fingerprintUsing(?Closure $callback): void
    {
        static::$fingerprintResolver = $callback;
    }

    public static function fingerprintResolver(): ?Closure
    {
        return static::$fingerprintResolver;
    }

    /** @var (Closure(array $event): mixed)|null */
    protected static ?Closure $beforeSend = null;

    /**
     * Inspect every event before it is recorded or sent. Return false to drop it.
     *
     *     TelescopeLens::beforeSend(fn (array $event) => $event['class'] !== MyNoisyException::class);
     */
    public static function beforeSend(?Closure $callback): void
    {
        static::$beforeSend = $callback;
    }

    public static function beforeSendCallback(): ?Closure
    {
        return static::$beforeSend;
    }

    /**
     * Attach data to any issue recorded later in this request, job or command.
     *
     *     TelescopeLens::context(['order_id' => $order->id, 'plan' => $team->plan]);
     */
    public static function context(array $context): void
    {
        static::quietly(fn () => app(Scope::class)->context($context));
    }

    /**
     * Tag any issue recorded later in this request, job or command. Tags are counted per
     * issue ("82 % of these come from tenant acme") and can be filtered on.
     */
    public static function tag(string $key, string|int|float|bool $value): void
    {
        static::quietly(fn () => app(Scope::class)->tag($key, is_bool($value) ? ($value ? 'yes' : 'no') : $value));
    }

    /** Leave a note in the trail of events shown with an issue. */
    public static function breadcrumb(string $message, array $data = [], string $type = 'app'): void
    {
        static::quietly(fn () => app(Scope::class)->breadcrumb($type, $message, $data));
    }

    /**
     * Record an exception you caught, without going through `report()`.
     * Returns false when it was ignored or already recorded.
     */
    public static function captureException(Throwable $e): bool
    {
        return (bool) static::quietly(fn () => app(Capturer::class)->captureException($e, handled: true));
    }

    /** Record a problem that is not an exception. Messages with the same wording group into one issue. */
    public static function captureMessage(string $message, string $level = 'error', array $context = []): bool
    {
        return (bool) static::quietly(fn () => app(Capturer::class)->captureMessage($message, $level, $context));
    }

    /**
     * Time a section of code. It shows in the request's timeline in Explore, with the
     * queries, HTTP calls and jobs that ran inside it nested under it.
     *
     *     $total = TelescopeLens::span('pricing.calculate', fn () => $pricing->for($cart));
     *     TelescopeLens::span('import.rows', function (Span $span) use ($rows) {
     *         $span->attribute('rows', count($rows));
     *         ...
     *     });
     *
     * Returns what the callback returns, and rethrows what it throws (the span is then
     * marked as an error). When Telescope is not recording, the callback just runs.
     *
     * @template T
     * @param  callable(Span): T  $callback
     * @param  array<string, mixed>  $attributes  Shown with the span; leave secrets out.
     * @return T
     */
    public static function span(string $name, callable $callback, array $attributes = []): mixed
    {
        $span = Span::start($name, $attributes);

        try {
            $result = $callback($span);
        } catch (Throwable $e) {
            $span->finish($e);

            throw $e;
        }

        $span->finish();

        return $result;
    }

    /**
     * Start a span to finish yourself, for code that cannot be wrapped in a closure.
     * Call finish() on it — a span never finished is not recorded.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function startSpan(string $name, array $attributes = []): Span
    {
        return Span::start($name, $attributes);
    }

    /** Monitoring code must never be the thing that breaks the application. */
    protected static function quietly(Closure $callback): mixed
    {
        try {
            return $callback();
        } catch (Throwable) {
            return null;
        }
    }

    /** standalone, agent or monitor. Anything else is standalone. */
    public static function mode(): string
    {
        $mode = strtolower((string) config('telescope-lens.mode', 'standalone'));

        return in_array($mode, ['agent', 'monitor'], true) ? $mode : 'standalone';
    }

    /**
     * Are the dashboard routes registered in this environment? They are off in production
     * until `telescope-lens.route.production_enabled` is set, and alert links point at them.
     */
    public static function dashboardEnabled(): bool
    {
        if (! config('telescope-lens.route.enabled', true)) {
            return false;
        }

        return ! app()->environment('production')
            || (bool) config('telescope-lens.route.production_enabled', false);
    }
}
