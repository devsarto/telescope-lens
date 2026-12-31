<?php

namespace DevSarto\TelescopeLens\Support;

/** Text that is cut to a length and then stored, or sent as JSON. */
class Text
{
    /**
     * The first `$bytes` bytes, never ending inside a character: half of one makes the whole
     * text invalid UTF-8, which `json_encode()` and PostgreSQL refuse.
     */
    public static function cut(string $text, int $bytes): string
    {
        return mb_strcut($text, 0, $bytes, 'UTF-8');
    }
}
