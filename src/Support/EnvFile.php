<?php

namespace DevSarto\TelescopeLens\Support;

/** Edits the text of a .env file so that reading it back gives exactly the value written. */
class EnvFile
{
    public static function has(string $content, string $key): bool
    {
        return preg_match(self::line($key), $content) === 1;
    }

    /** The text after `KEY=`, as written; null when there is no such line. */
    public static function raw(string $content, string $key): ?string
    {
        return preg_match(self::line($key), $content, $m) === 1 ? trim($m[1]) : null;
    }

    /** Replaces the key's line, or adds one at the end. */
    public static function set(string $content, string $key, string $value): string
    {
        $line = $key . '=' . self::quote($value);

        if (self::has($content, $key)) {
            // A callback: `$1` or `\1` in a value (an API key) is not a reference.
            return (string) preg_replace_callback(self::line($key), fn () => $line, $content);
        }

        return ($content === '' || str_ends_with($content, "\n") ? $content : $content . PHP_EOL) . $line . PHP_EOL;
    }

    public static function rename(string $content, string $from, string $to): string
    {
        return (string) preg_replace('/^' . preg_quote($from, '/') . '=/m', $to . '=', $content);
    }

    /** Quoted when the value has anything a .env file gives a meaning to (a space, `#`, `$`, a quote). */
    public static function quote(string $value): string
    {
        return preg_match('#^[A-Za-z0-9_.:/@+,=~-]*$#', $value) === 1
            ? $value
            : '"' . strtr($value, ['\\' => '\\\\', '"' => '\\"', '$' => '\\$', "\n" => '\\n']) . '"';
    }

    private static function line(string $key): string
    {
        return '/^' . preg_quote($key, '/') . '=([^\r\n]*)/m';
    }
}
