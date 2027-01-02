<?php

namespace Lens\Laravel;

/** Which family of browsers and systems sent a request, without versions. What is not known is "Other" and no guess. */
final class UserAgent
{
    private const BROWSERS = [
        'Bot'         => '/bot|crawl|spider|slurp|facebookexternalhit|monitor/i',
        'Edge'        => '/Edg(e|A|iOS)?\//',
        'Opera'       => '/OPR\/|Opera/',
        'Firefox'     => '/(Firefox|FxiOS)\//',
        'Chrome'      => '/(Chrome|CriOS)\//',
        'Safari'      => '/Version\/.*Safari\//',
        'Postman'     => '/PostmanRuntime/',
        'HTTP client' => '/^(curl|wget|GuzzleHttp|python-requests|okhttp|axios|Symfony)/i',
    ];

    private const SYSTEMS = [
        'Windows'  => '/Windows/',
        'Android'  => '/Android/',
        'iOS'      => '/iPhone|iPad|iPod/',
        'macOS'    => '/Mac OS X|Macintosh/',
        'ChromeOS' => '/CrOS/',
        'Linux'    => '/Linux/',
    ];

    /** @return array{browser?: string, os?: string} nothing when it does not say what it is */
    public static function facts(?string $agent): array
    {
        $agent = substr((string) $agent, 0, 500);

        return $agent === '' ? [] : ['browser' => self::first(self::BROWSERS, $agent), 'os' => self::first(self::SYSTEMS, $agent)];
    }

    /** @param array<string, string> $patterns */
    private static function first(array $patterns, string $agent): string
    {
        foreach ($patterns as $name => $pattern) {
            if (preg_match($pattern, $agent) === 1) {
                return $name;
            }
        }

        return 'Other';
    }
}
