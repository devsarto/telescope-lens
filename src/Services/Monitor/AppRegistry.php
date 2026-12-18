<?php

namespace DevSarto\TelescopeLens\Services\Monitor;

use DevSarto\TelescopeLens\TelescopeLens;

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
    /** @return array<string, array{token: string, health_url: ?string, url: ?string, alerts: bool, public_key: ?string, allowed_origins: list<string>}> */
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

            // The public key is printed in pages. Were it the token, the token would leak.
            $public = is_array($app) ? trim((string) ($app['public_key'] ?? '')) : '';

            $apps[$name] = [
                'token'      => $token,
                'public_key' => strlen($public) >= 16 && ! hash_equals($token, $public) ? $public : null,
                'allowed_origins' => is_array($app) ? array_values(array_filter(array_map('strval', (array) ($app['allowed_origins'] ?? [])))) : [],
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

    /**
     * The applications a browser may report as, by name: on a monitor those of `monitor.apps`
     * that have a public key, otherwise this application alone (named '', as its own issues are).
     * An agent has none: its browsers report to the monitor.
     *
     * @return array<string, array{public_key: string, allowed_origins: list<string>, alerts: bool}>
     */
    public function browserApps(): array
    {
        $mode = TelescopeLens::mode();

        if ($mode === 'monitor') {
            $found = [];
            foreach ($this->all() as $name => $app) {
                if ($app['public_key'] !== null) {
                    $found[$name] = ['public_key' => $app['public_key'], 'allowed_origins' => $app['allowed_origins'], 'alerts' => $app['alerts']];
                }
            }

            return $found;
        }

        $key = trim((string) config('telescope-lens.browser.public_key', ''));
        if ($mode === 'agent' || strlen($key) < 16) {
            return [];
        }

        return ['' => [
            'public_key'      => $key,
            'allowed_origins' => array_values(array_filter(array_map('strval', (array) config('telescope-lens.browser.allowed_origins', [])))),
            'alerts'          => true,
        ]];
    }

    /** The application a public key belongs to (null when none), in constant time. */
    public function byPublicKey(?string $key): ?string
    {
        if ($key === null || $key === '') {
            return null;
        }

        $found = null;
        foreach ($this->browserApps() as $name => $app) {
            if (hash_equals($app['public_key'], $key)) {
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
