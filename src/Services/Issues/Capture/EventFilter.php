<?php

namespace DevSarto\TelescopeLens\Services\Issues\Capture;

use DevSarto\TelescopeLens\Services\Privacy\Redactor;
use DevSarto\TelescopeLens\TelescopeLens;
use Illuminate\Database\QueryException;

/**
 * The one place an event passes before it is stored, spooled or sent anywhere:
 * dropped if the application said to ignore it, scrubbed if it said to.
 *
 * It runs where the event is captured — inside the application — because that
 * is where its classes can be loaded (`ignore_exceptions` accepts parent
 * classes and interfaces) and because nothing unscrubbed should leave the
 * server in agent mode.
 */
class EventFilter
{
    public function __construct(private readonly Redactor $redactor) {}

    public function accepts(array $event): bool
    {
        $class = (string) ($event['class'] ?? '');

        if ($this->isOwnStorageFailure($class, (string) ($event['message'] ?? ''))) {
            return false;
        }

        if (($event['type'] ?? 'exception') !== 'log') {
            foreach ((array) config('telescope-lens.issues.ignore_exceptions', []) as $ignored) {
                if (is_string($ignored) && $ignored !== ''
                    && ($class === ltrim($ignored, '\\') || is_a($class, $ignored, true))) {
                    return false;
                }
            }
        }

        $message = (string) ($event['message'] ?? '');
        foreach ((array) config('telescope-lens.issues.ignore.messages', []) as $pattern) {
            if ($this->matchesText($pattern, $message)) {
                return false;
            }
        }

        $path = ltrim((string) ($event['request']['uri'] ?? ''), '/');
        if ($path !== '' || isset($event['request'])) {
            $path = (string) strtok($path, '?');
            foreach ((array) config('telescope-lens.issues.ignore.paths', []) as $pattern) {
                if (is_string($pattern) && $pattern !== '' && fnmatch(ltrim($pattern, '/'), $path)) {
                    return false;
                }
            }
        }

        $agent = (string) ($event['request']['user_agent'] ?? '');
        if ($agent !== '') {
            foreach ((array) config('telescope-lens.issues.ignore.user_agents', []) as $needle) {
                if (is_string($needle) && $needle !== '' && stripos($agent, $needle) !== false) {
                    return false;
                }
            }
        }

        if ($callback = TelescopeLens::beforeSendCallback()) {
            return $callback($event) !== false;
        }

        return true;
    }

    /** Masks secrets and personal data in everything free-form, when scrubbing is on. */
    public function scrub(array $event, bool $force = false): array
    {
        if (! $force && ! static::scrubbing()) {
            return $event;
        }

        foreach (['message', 'culprit'] as $key) {
            if (is_string($event[$key] ?? null)) {
                $event[$key] = $this->redactor->mask($event[$key]);
            }
        }

        if (is_array($event['request'] ?? null) && is_string($event['request']['uri'] ?? null)) {
            $event['request']['uri'] = $this->redactor->mask($event['request']['uri']);
        }

        foreach (['context', 'breadcrumbs', 'chain', 'line_preview'] as $key) {
            if (is_array($event[$key] ?? null)) {
                $event[$key] = $this->maskDeep($event[$key]);
            } elseif (is_string($event[$key] ?? null)) {
                $event[$key] = $this->redactor->mask($event[$key]);
            }
        }

        return $event;
    }

    /**
     * `privacy.redact_stored`: true / false, or null to decide by mode — on for agents and production.
     */
    public static function scrubbing(): bool
    {
        $setting = config('telescope-lens.privacy.redact_stored');

        return $setting === null
            ? (config('telescope-lens.mode', 'standalone') === 'agent' || app()->environment('production'))
            : filter_var($setting, FILTER_VALIDATE_BOOLEAN);
    }

    private function maskDeep(array $data): array
    {
        array_walk_recursive($data, function (&$value) {
            if (is_string($value)) {
                $value = $this->redactor->mask($value);
            }
        });

        return $data;
    }

    /**
     * A query on Telescope's or this package's own tables failed — typically Telescope
     * writing before its migrations ran (during `composer require`), or the telemetry
     * database being down. That is the monitoring failing, not the application: it stays
     * in the Laravel log, `telescope-lens:status` reports the storage, and it is not
     * turned into an issue in the application's backlog.
     */
    private function isOwnStorageFailure(string $class, string $message): bool
    {
        return $class !== ''
            && is_a($class, QueryException::class, true)
            && preg_match('/\btelescope_(entries|entries_tags|monitoring|vectors|lens_\w+)\b/i', $message) === 1;
    }

    /** A pattern is a regular expression when it is delimited like one, otherwise a case-insensitive substring. */
    private function matchesText(mixed $pattern, string $text): bool
    {
        if (! is_string($pattern) || $pattern === '') {
            return false;
        }

        if (preg_match('/^([\/#~]).+\1[a-zA-Z]*$/s', $pattern) === 1) {
            return @preg_match($pattern, $text) === 1;
        }

        return stripos($text, $pattern) !== false;
    }
}
