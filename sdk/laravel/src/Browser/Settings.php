<?php

namespace Lens\Laravel\Browser;

/** What lensd and the pages have to agree on, so that errors come from browsers: see config/lens.php. */
final class Settings
{
    /** In the address of the application: our own pages, and below "api" what nginx passes on to lensd. */
    public const PATH = 'lens-browser';

    /** Where lensd listens when nothing else is set. */
    private const ADDRESS = '127.0.0.1:4890';

    /** Where "artisan serve" answers, whatever APP_URL says. */
    private const SERVE = ['http://127.0.0.1:8000', 'http://localhost:8000'];

    /**
     * @param array<string, mixed> $lens config/lens.php
     * @param array<string, mixed> $app config/app.php
     */
    public function __construct(private readonly array $lens, private readonly array $app) {}

    public static function current(): self
    {
        return new self((array) config('lens'), (array) config('app'));
    }

    public function isWanted(): bool
    {
        return (bool) ($this->lens['browser'] ?? false);
    }

    public function isOn(): bool
    {
        return $this->isWanted() && $this->problem() === null;
    }

    /** In words, what is wrong with the settings. lensd would not even start with some of these, so then it does not get them. */
    public function problem(): ?string
    {
        if ((string) ($this->app['key'] ?? '') === '') {
            return 'APP_KEY is empty, and the public key for pages is made of it. Run: php artisan key:generate';
        }
        if (self::origin((string) ($this->app['url'] ?? '')) === null) {
            return 'APP_URL is "' . ($this->app['url'] ?? '') . '". It must be the address people open, such as https://shop.example.com.';
        }
        foreach (['browser_origins' => 'LENS_BROWSER_ORIGINS', 'browser_apis' => 'LENS_BROWSER_APIS'] as $setting => $name) {
            foreach ($this->list($setting) as $address) {
                if (self::origin($address) === null) {
                    return "{$name} has \"{$address}\". Each must be like https://app.example.com, with a comma between them. A * is not possible.";
                }
            }
        }
        if (preg_match('~^(\[[\da-f:.]+]|[a-z\d._-]+):\d{1,5}$~Di', $this->address()) !== 1) {
            return "LENS_BROWSER_ADDRESS is \"{$this->address()}\". It must be an address and a port, such as 127.0.0.1:4891.";
        }
        $port = self::port($this->address());
        foreach (['LENS_WEB_ADDRESS' => (string) ($this->lens['web_address'] ?? '') ?: ':4880', 'LENS_PORT' => ':' . (($this->lens['port'] ?? '') ?: 4870)] as $name => $address) {
            if (self::port($address) === $port) {
                return "They need a port of their own, and {$port} is that of {$name}. Set another one, such as LENS_BROWSER_ADDRESS=127.0.0.1:" . ($port + 1) . '.';
            }
        }

        return null;
    }

    /** Public: every visitor can read it. Made of APP_KEY, which cannot be found from it, so that nobody has to keep it. */
    public function key(): string
    {
        return substr(hash_hmac('sha256', 'the public key of lens for browsers', (string) $this->app['key']), 0, 32);
    }

    private static function port(string $address): int
    {
        return (int) substr((string) strrchr($address, ':'), 1);
    }

    public function address(): string
    {
        return (string) ($this->lens['browser_address'] ?? '') ?: self::ADDRESS;
    }

    /** Where lensd answers on this computer, without a server in front of it. */
    public function direct(): string
    {
        return 'http://' . preg_replace('~^(0\.0\.0\.0|\[::]):~', '127.0.0.1:', $this->address());
    }

    /** The address of the application, as a browser writes it. */
    public function application(): string
    {
        return (string) self::origin((string) $this->app['url']);
    }

    /** On a laptop there is no nginx that could pass anything on: the page sends to lensd itself. */
    public function isDirect(): bool
    {
        return ($this->app['env'] ?? null) === 'local';
    }

    /** Where a page sends to, up to what the SDK adds: /api/1/envelope/. */
    public function base(): string
    {
        return $this->isDirect() ? $this->direct() : $this->application() . '/' . self::PATH;
    }

    /** As the SDK wants it. Lens does not use the number. */
    public function dsn(): string
    {
        return str_replace('://', "://{$this->key()}@", $this->base()) . '/1';
    }

    /** @return list<string> the pages that may send */
    public function origins(): array
    {
        return array_values(array_unique([$this->application(), ...($this->isDirect() ? self::SERVE : []), ...$this->others()]));
    }

    /** @return list<string> pages that this application does not make */
    public function others(): array
    {
        return array_map(self::origin(...), $this->list('browser_origins'));
    }

    /** @return list<string> other domains whose requests get the trace of the page */
    public function apis(): array
    {
        return array_map(self::origin(...), $this->list('browser_apis'));
    }

    /** @return list<string> for lensd */
    public function flags(): array
    {
        return $this->isOn() ? ['-http-address', $this->address(), '-http-keys', $this->key(), '-http-origins', implode(',', $this->origins())] : [];
    }

    /** As a browser writes it in Origin: small letters, xn-- for other alphabets, no usual port. Null: it is none. */
    private static function origin(string $url): ?string
    {
        $parts  = parse_url(trim($url)) ?: [];
        $scheme = strtolower($parts['scheme'] ?? '');
        $host   = strtolower($parts['host'] ?? '');
        if (preg_match('/[^\x00-\x7f]/', $host) === 1) {
            $host = function_exists('idn_to_ascii') ? (string) idn_to_ascii($parts['host']) : '';
        }
        if (! in_array($scheme, ['http', 'https'], true) || preg_match('/^(\[[\da-f:.]+]|[a-z\d._-]+)$/D', $host) !== 1) {
            return null;
        }
        $port = $parts['port'] ?? null;

        return "{$scheme}://{$host}" . ($port === null || $port === ['http' => 80, 'https' => 443][$scheme] ? '' : ":{$port}");
    }

    /** @return list<string> */
    private function list(string $setting): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) ($this->lens[$setting] ?? '')))));
    }
}
