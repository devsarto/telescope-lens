<?php

namespace DevSarto\TelescopeLens\Services\Monitor;

/**
 * The applications allowed to report to this monitor.
 *
 * Configured in `telescope-lens.monitor.apps`, either as an array
 *
 *     'shop' => ['token' => '…', 'health_url' => 'https://shop.example.com/up'],
 *
 * or, for simple setups, in one environment variable:
 *
 *     TELESCOPE_LENS_MONITOR_APPS="shop:token-one,billing:token-two"
 */
class AppRegistry
{
    /** @return array<string, array{token: string, health_url: ?string, url: ?string, alerts: bool}> */
    public function all(): array
    {
        $apps = [];

        $configured = config('telescope-lens.monitor.apps', []);
        if (is_string($configured)) {
            $pairs      = array_filter(array_map('trim', explode(',', $configured)));
            $configured = [];
            foreach ($pairs as $pair) {
                [$name, $token] = array_pad(explode(':', $pair, 2), 2, '');
                $configured[trim($name)] = ['token' => trim($token)];
            }
        }

        foreach ((array) $configured as $name => $app) {
            $name  = $this->cleanName((string) $name);
            $token = is_array($app) ? (string) ($app['token'] ?? '') : (string) $app;

            // A short token is a guessable token; such an app is treated as not configured.
            if ($name === '' || strlen($token) < 16) {
                continue;
            }

            $apps[$name] = [
                'token'      => $token,
                'alerts'     => ! is_array($app) || ($app['alerts'] ?? true),
                'health_url' => is_array($app) ? (($app['health_url'] ?? null) ?: null) : null,
                'url'        => is_array($app) ? (($app['url'] ?? null) ?: null) : null,
            ];
        }

        return $apps;
    }

    /** The application a bearer token belongs to. Compared in constant time. */
    public function byToken(?string $token): ?string
    {
        if ($token === null || $token === '') {
            return null;
        }

        $found = null;
        foreach ($this->all() as $name => $app) {
            if (hash_equals($app['token'], $token)) {
                $found = $name;
            }
        }

        return $found;
    }

    public function cleanName(string $name): string
    {
        return substr(preg_replace('/[^A-Za-z0-9 _.-]/', '', trim($name)) ?? '', 0, 100);
    }
}
