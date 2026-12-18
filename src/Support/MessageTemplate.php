<?php

namespace DevSarto\TelescopeLens\Support;

/** "Order 4812 failed for a@b.c" and "Order 77 failed for x@y.z" → one template, so they group as one issue. */
final class MessageTemplate
{
    public static function of(string $message): string
    {
        $message = mb_substr($message, 0, 500);
        $message = preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', '<uuid>', $message) ?? $message;
        $message = preg_replace('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', '<email>', $message) ?? $message;
        $message = preg_replace('/"[^"]*"|\'[^\']*\'/', '<str>', $message) ?? $message;
        $message = preg_replace('/\b[0-9a-f]{12,}\b/i', '<hex>', $message) ?? $message;
        $message = preg_replace('/\d+/', '<n>', $message) ?? $message;

        return trim(preg_replace('/\s+/', ' ', $message) ?? $message);
    }
}
