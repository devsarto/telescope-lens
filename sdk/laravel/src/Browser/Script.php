<?php

namespace Lens\Laravel\Browser;

use Illuminate\Foundation\Vite;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Middleware\ValidateSignature;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;

/** Serves browser/page.js, which has Sentry's SDK in it, from the application itself, and the page that sends a test error. */
final class Script
{
    private const FOLDER = __DIR__ . '/../../browser/';

    private const TEST = 'lens.browser.test';

    /** The beginning of the SHA-256 sum of page.js. It is in the address, so that a browser can keep the file for a year. */
    public const VERSION = 'c5c292a7';

    private const YEAR = 31_536_000;

    /** Without ".js": a server often looks for files with that name itself, and never asks PHP. No session and no cookie. */
    public static function routes(): void
    {
        Route::get(Settings::PATH . '/page/{version}', [self::class, 'page'])->name('lens.browser.page');
        Route::get(Settings::PATH . '/test-script', [self::class, 'testScript'])->name('lens.browser.test-script');
        Route::get(Settings::PATH . '/test', [self::class, 'test'])->name(self::TEST)->middleware(ValidateSignature::relative());
    }

    /** False: the routes were cached before this was turned on. */
    public static function hasRoutes(): bool
    {
        return Route::has(self::TEST);
    }

    /** For an hour, and only for who has the link. Without the domain, which PHP behind a proxy can see wrongly. */
    public static function testPath(): string
    {
        return URL::temporarySignedRoute(self::TEST, 3600, absolute: false);
    }

    public static function tag(Request $request, ?string $nonce): string
    {
        return self::element($request, '/page/' . self::VERSION, $nonce);
    }

    private static function element(Request $request, string $path, ?string $nonce = null): string
    {
        $nonce ??= app()->resolved(Vite::class) ? app(Vite::class)->cspNonce() : null;

        return '<script defer src="' . e($request->getBaseUrl() . '/' . Settings::PATH . $path) . '"' . ($nonce === null ? '' : ' nonce="' . e($nonce) . '"') . '></script>';
    }

    public function page(Request $request, string $version): Response
    {
        // A page that was open during an update asks for the older one. It gets the new one, and may not keep it.
        return self::file($request, 'page.js', $version === self::VERSION ? 'public, max-age=' . self::YEAR . ', immutable' : 'no-cache');
    }

    public function testScript(Request $request): Response
    {
        return self::file($request, 'test.js', 'no-cache');
    }

    /** nginx packs only HTML unless it is told otherwise. */
    private static function file(Request $request, string $name, string $keep): Response
    {
        $text    = (string) file_get_contents(self::FOLDER . $name);
        $headers = ['Content-Type' => 'text/javascript; charset=utf-8', 'Cache-Control' => $keep, 'Vary' => 'Accept-Encoding', 'X-Content-Type-Options' => 'nosniff'];
        if (function_exists('gzencode') && ! ini_get('zlib.output_compression') && in_array('gzip', $request->getEncodings(), true)) {
            return new Response(gzencode($text), 200, $headers + ['Content-Encoding' => 'gzip']);
        }

        return new Response($text, 200, $headers);
    }

    public function test(Request $request): Response
    {
        $tags = self::element($request, '/test-script') . Page::script();

        return new Response(<<<HTML
            <!doctype html>
            <html lang="en">
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width">
            <meta name="robots" content="noindex">
            <title>Lens: errors from browsers</title>
            {$tags}
            <h1>Errors from browsers</h1>
            <p><button id="send">Send a test error</button></p>
            <p id="result" role="status">This page makes an error, as a page of yours could, and says what became of it.</p>
            <p>A page that starts Sentry itself sends nothing to Lens.</p>
            </html>
            HTML, 200, ['Cache-Control' => 'no-store']);
    }
}
