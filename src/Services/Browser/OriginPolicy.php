<?php

namespace DevSarto\TelescopeLens\Services\Browser;

/** Is a request's Origin one the application listed? `https://*.example.com` matches its subdomains, not the bare domain. */
final class OriginPolicy
{
    /** @param list<string> $allowed */
    public function allows(string $origin, array $allowed): bool
    {
        $origin = strtolower(rtrim($origin, '/'));

        // No Origin: not a browser's cross-origin or POST request. Nothing to check it against.
        if ($origin === '' || $origin === 'null' || preg_match('#^https?://[a-z0-9.\-]+(:\d+)?$#', $origin) !== 1) {
            return false;
        }

        foreach ($allowed as $pattern) {
            $pattern = strtolower(rtrim(trim($pattern), '/'));
            if ($pattern === '') {
                continue;
            }
            $regex = '#^' . str_replace('\*', '[a-z0-9-]+(?:\.[a-z0-9-]+)*', preg_quote($pattern, '#')) . '$#';
            if (preg_match($regex, $origin) === 1) {
                return true;
            }
        }

        return false;
    }
}
