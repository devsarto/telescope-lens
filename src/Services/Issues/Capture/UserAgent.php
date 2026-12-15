<?php

namespace DevSarto\TelescopeLens\Services\Issues\Capture;

/**
 * Just enough user-agent reading for a "browser" and an "os" tag: families,
 * not versions. Anything unrecognised is "Other" rather than a guess.
 */
class UserAgent
{
    public static function browser(string $agent): ?string
    {
        if ($agent === '') {
            return null;
        }

        return match (true) {
            (bool) preg_match('/bot|crawl|spider|slurp|facebookexternalhit|monitor/i', $agent) => 'Bot',
            str_contains($agent, 'Edg/') || str_contains($agent, 'Edge/')                      => 'Edge',
            str_contains($agent, 'OPR/') || str_contains($agent, 'Opera')                      => 'Opera',
            str_contains($agent, 'Firefox/')                                                   => 'Firefox',
            str_contains($agent, 'Chrome/') || str_contains($agent, 'CriOS/')                  => 'Chrome',
            str_contains($agent, 'Safari/') && str_contains($agent, 'Version/')                => 'Safari',
            str_contains($agent, 'PostmanRuntime')                                             => 'Postman',
            (bool) preg_match('/^(curl|wget|GuzzleHttp|python-requests|okhttp|axios|Symfony)/i', $agent) => 'HTTP client',
            default                                                                            => 'Other',
        };
    }

    public static function os(string $agent): ?string
    {
        if ($agent === '') {
            return null;
        }

        return match (true) {
            str_contains($agent, 'Windows')                                 => 'Windows',
            str_contains($agent, 'Android')                                 => 'Android',
            (bool) preg_match('/iPhone|iPad|iPod/', $agent)                 => 'iOS',
            str_contains($agent, 'Mac OS X') || str_contains($agent, 'Macintosh') => 'macOS',
            str_contains($agent, 'CrOS')                                    => 'ChromeOS',
            str_contains($agent, 'Linux')                                   => 'Linux',
            default                                                         => 'Other',
        };
    }
}
