<?php

namespace DevSarto\TelescopeLens\Support;

use Illuminate\Support\Facades\Log;

/**
 * The package's own log lines. Every one goes through here.
 *
 * Each line starts with `telescope-lens: ` and carries the `telescope_lens` context flag,
 * so log capture can always tell the package's warnings from the application's and never
 * files them as issues. Writing a log line never throws: a broken log channel must not
 * break the code that was only reporting a problem.
 */
final class LensLog
{
    public const PREFIX = 'telescope-lens: ';
    public const MARKER = 'telescope_lens';

    public static function debug(string $message, array $context = []): void
    {
        self::write('debug', $message, $context);
    }

    public static function warning(string $message, array $context = []): void
    {
        self::write('warning', $message, $context);
    }

    public static function error(string $message, array $context = []): void
    {
        self::write('error', $message, $context);
    }

    /** Was this log line written by the package? */
    public static function isOwn(string $message, array $context): bool
    {
        return ! empty($context[self::MARKER]) || str_starts_with($message, self::PREFIX);
    }

    private static function write(string $level, string $message, array $context): void
    {
        try {
            // The level's own method, not Log::log(): spies and channels that listen for warning() see it.
            Log::{$level}(self::PREFIX . $message, [self::MARKER => true] + $context);
        } catch (\Throwable) {
        }
    }
}
