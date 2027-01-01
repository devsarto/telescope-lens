<?php

namespace Lens\Laravel\Browser;

use Illuminate\Foundation\Vite;
use Illuminate\Http\Request;
use Lens\Laravel\Recorder;
use Lens\Laravel\Requests;
use Symfony\Component\HttpFoundation\Response;

/** What the two Blade directives write into a page. Of a page that has none of them nothing is changed. */
final class Page
{
    /** Ours, and not that of another package. The SDKs of Sentry look for a meta tag with this name. */
    private const BEGIN = '<meta data-lens name="sentry-trace" content="';
    private const END   = '</script>';

    /** With one of these a cache between PHP and the browser can give the page to everybody. */
    private const SHARED = ['CDN-Cache-Control', 'Cloudflare-CDN-Cache-Control', 'Surrogate-Control', 'X-Accel-Expires'];

    /** @param array{release?: ?string, commit?: ?string} $version of the application */
    public function __construct(private readonly Settings $settings, private readonly Requests $requests, private readonly array $version) {}

    /** @lensBrowser: for a page whose own JavaScript imports browser/lens.js. Nothing when Lens or this part of it is off. */
    public static function data(): string
    {
        return self::write(static fn (self $page): string => $page->tags($page->requests->trace()));
    }

    /** @lensBrowserScript: for a page without a build. A page with a strict Content-Security-Policy may need the nonce. */
    public static function script(?string $nonce = null): string
    {
        return self::write(static function (self $page) use ($nonce): string {
            $nonce ??= app()->resolved(Vite::class) ? app(Vite::class)->cspNonce() : null;

            return $page->tags($page->requests->trace()) . Script::tag(app('request'), $nonce);
        });
    }

    /** A view must not fail because of Lens. */
    private static function write(callable $html): string
    {
        $text = '';
        Recorder::safely(static function () use (&$text, $html): void {
            if (app()->bound(self::class)) {
                $text = $html(app(self::class));
            }
        });

        return $text;
    }

    /**
     * A page from a cache in PHP has the trace and the user of whoever it was made for: it gets those of now. One that a
     * cache on the way may keep gets none.
     */
    public function correct(Response $response): void
    {
        if (! str_contains((string) $response->headers->get('Content-Type', 'text/html'), 'html')) {
            return;
        }
        $html  = $response->getContent();   // false when it is a file or a stream
        $begin = $html === false ? false : strpos($html, self::BEGIN);
        if ($begin === false) {
            return;
        }
        $trace = self::isShared($response) ? null : $this->requests->trace();
        if ($trace !== null && substr_compare($html, $trace, $begin + strlen(self::BEGIN), 32) === 0) {
            return;
        }
        $end  = strpos($html, self::END, $begin) + strlen(self::END);
        $html = substr_replace($html, $this->tags($trace), $begin, $end - $begin);
        // setContent() would forget what it was made of, which tests of an application ask for.
        $original = $response->original ?? null;
        $response->setContent($html);
        if ($original !== null) {
            $response->original = $original;
        }
        if ($response->headers->has('Content-Length')) {
            $response->headers->set('Content-Length', (string) strlen($html));
        }
    }

    private static function isShared(Response $response): bool
    {
        $headers = $response->headers;

        return $headers->hasCacheControlDirective('public') || $headers->hasCacheControlDirective('s-maxage')
            || array_filter(self::SHARED, $headers->has(...)) !== [];
    }

    /** The data is no script for a browser, so a Content-Security-Policy does not stop it. */
    private function tags(?string $trace): string
    {
        $data = array_filter([
            'dsn'         => $this->settings->dsn(),
            'environment' => app()->environment(),
            'release'     => $this->version['release'] ?? $this->version['commit'] ?? null,
            'apis'        => $this->settings->apis(),
            'time'        => $trace === null ? null : (int) (microtime(true) * 1000),
            'user'        => $trace === null ? null : self::user(),
        ]);

        return self::BEGIN . ($trace === null ? '' : $trace . '-' . bin2hex(random_bytes(8))) . '">'
            . '<script type="application/json" id="lens-browser">'
            . json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)
            . self::END;
    }

    /** An application can use the e-mail address as the id. That one stays here. */
    private static function user(): ?string
    {
        $id = Requests::user();

        return is_scalar($id) && ! str_contains((string) $id, '@') ? (string) $id : null;
    }
}
