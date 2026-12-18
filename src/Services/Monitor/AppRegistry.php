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
                'allowed_origins' => is_array($app) ? array_values(array_filter(array_map('strval', array_filter((array) ($app['allowed_origins'] ?? []), 'is_scalar')))) : [],
                // The environments a browser of this application may report as; empty: this monitor's own.
                'environments'    => is_array($app) ? array_values(array_filter(array_map('strval', array_filter((array) ($app['environments'] ?? []), 'is_scalar')))) : [],
                // Browser errors alert only when the application asks for it.
                'browser_alerts'  => is_array($app) && ! empty($app['browser_alerts']),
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
     * Every secret that authenticates a server: the token of each application of a monitor and
     * the token this application reports with as an agent. None of them may ever be a browser key.
     *
     * @return list<string>
     */
    public function privateTokens(): array
    {
        $tokens = array_map(fn (array $app) => $app['token'], array_values($this->all()));
        $agent  = config('telescope-lens.agent.token');
        if (is_string($agent) && $agent !== '') {
            $tokens[] = $agent;
        }

        return $tokens;
    }

    /** Is this string one of the private tokens? Compared in constant time against each. */
    public function isPrivateToken(string $key): bool
    {
        $hit = false;
        foreach ($this->privateTokens() as $token) {
            $hit = hash_equals($token, $key) || $hit;
        }

        return $hit;
    }

    /**
     * The applications a browser may report as, by name: on a monitor those of `monitor.apps`
     * that have a public key, plus this application itself (named '', as its own issues are) when
     * it has a key of its own. An agent has none: its browsers report to the monitor.
     *
     * Fails closed: a key two applications share belongs to none of them, and a key that is
     * also a private token is not a browser key at all.
     *
     * @return array<string, array{public_key: string, allowed_origins: list<string>, environments: list<string>, alerts: bool}>
     *         `environments` is empty for this application (its own environment is used).
     */
    public function browserApps(): array
    {
        $mode = TelescopeLens::mode();
        if ($mode === 'agent') {
            return [];
        }

        $candidates = [];
        if ($mode === 'monitor') {
            foreach ($this->all() as $name => $app) {
                if ($app['public_key'] !== null) {
                    $candidates[$name] = [
                        'public_key'      => $app['public_key'],
                        'allowed_origins' => $app['allowed_origins'],
                        'environments'    => $app['environments'],
                        'alerts'          => $app['browser_alerts'],
                    ];
                }
            }
        }

        $key = trim((string) config('telescope-lens.browser.public_key', ''));
        if (strlen($key) >= 16) {
            $candidates[''] = [
                'public_key'      => $key,
                'allowed_origins' => array_values(array_filter(array_map('strval', array_filter((array) config('telescope-lens.browser.allowed_origins', []), 'is_scalar')))),
                'environments'    => [],
                'alerts'          => (bool) config('telescope-lens.browser.alerts', false),
            ];
        }

        $uses = array_count_values(array_column($candidates, 'public_key'));

        return array_filter($candidates, fn (array $app) => $uses[$app['public_key']] === 1 && ! $this->isPrivateToken($app['public_key']));
    }

    /**
     * The key this application's pages may print, or null. In an agent it is the key its monitor
     * gave it; anywhere else it must be the one `browserApps()` accepts for this application.
     */
    public function pageKey(): ?string
    {
        $key = trim((string) config('telescope-lens.browser.public_key', ''));
        if (strlen($key) < 16 || $this->isPrivateToken($key)) {
            return null;
        }

        return TelescopeLens::mode() === 'agent' || isset($this->browserApps()['']) ? $key : null;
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
