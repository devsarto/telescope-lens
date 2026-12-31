<?php

namespace Lens;

/** @internal The format counts bytes, and refuses text that is not UTF-8. */
final class Utf8
{
    /** Valid UTF-8 of at most $limit bytes, never cut inside a character. */
    public static function cut(string $text, int $limit): string
    {
        $text = self::shorten($text, $limit);
        if (preg_match('//u', $text) === 1) {
            return $text;
        }
        // Each bad byte becomes a 3-byte sign, so the text can be too long again.
        $text = json_decode((string) json_encode($text, JSON_INVALID_UTF8_SUBSTITUTE));

        return self::shorten((string) $text, $limit);
    }

    private static function shorten(string $text, int $limit): string
    {
        if (strlen($text) <= $limit) {
            return $text;
        }
        // A character has at most 3 bytes after its first.
        for ($end = $limit; $end > max(0, $limit - 3) && (ord($text[$end]) & 0xC0) === 0x80; $end--);

        return substr($text, 0, max(0, $end));
    }
}
