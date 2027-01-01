<?php

namespace Lens\Laravel\Tests;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Vite;
use Lens\Laravel\Browser\CorrectPage;
use Lens\Laravel\Browser\Page;
use Lens\Laravel\Browser\Script;
use Lens\Laravel\Browser\Settings;
use Lens\Laravel\Requests;
use PHPUnit\Framework\Attributes\DataProvider;

/** What the package writes into pages. That a browser understands it is shown by browser/run.sh. */
final class BrowserTest extends TestCase
{
    /** @var array<string, mixed> what a test sets before the providers read it */
    private array $setting = [];

    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app);
        $app['config']->set('lens.browser', true);
        $app['config']->set('lens.release', '1.4.0');
        $app['config']->set('app.url', 'https://Shop.example.com:443/');
        $app['config']->set($this->setting);
    }

    public function test_a_page_has_the_trace_of_its_request_and_what_the_sdk_needs(): void
    {
        $this->page('@lensBrowser');
        $html  = $this->get('/page')->assertOk()->getContent();
        $trace = $this->message()['trace'];
        self::assertMatchesRegularExpression("/<meta data-lens name=\"sentry-trace\" content=\"{$trace}-[0-9a-f]{16}\">/", $html);
        $data = self::data($html);
        self::assertEqualsWithDelta(microtime(true) * 1000, $data['time'], 60_000);
        unset($data['time']);
        $key = (new Settings([], config('app')))->key();
        self::assertSame(['dsn' => "https://{$key}@shop.example.com/lens-browser/1", 'environment' => 'testing', 'release' => '1.4.0'], $data);
        self::assertStringNotContainsString('<script defer', $html);
    }

    public function test_a_page_that_did_not_ask_is_the_same_byte_for_byte(): void
    {
        Route::get('/other', static fn () => response('<html><head></head></html>')->header('Cache-Control', 'public'));
        $response = $this->get('/other');
        self::assertSame('<html><head></head></html>', $response->getContent());
        self::assertSame(['cache-control', 'content-type', 'date'], array_values(array_diff(self::sorted($response->headers->keys()), ['set-cookie'])));
    }

    public function test_a_page_without_a_build_also_gets_the_script(): void
    {
        $this->page('@lensBrowserScript');
        self::assertStringContainsString('</script><script defer src="/lens-browser/page/' . Script::VERSION . '"></script>', $this->get('/page')->getContent());

        $this->page("@lensBrowserScript('a\"b')");
        self::assertStringContainsString(' nonce="a&quot;b">', $this->get('/page')->getContent());

        Vite::useCspNonce('of-vite');
        $this->page('@lensBrowserScript');
        self::assertStringContainsString(' nonce="of-vite">', $this->get('/page')->getContent());
        self::assertSame(2, substr_count($this->get(Script::testPath())->getContent(), ' nonce="of-vite">'));
    }

    public function test_values_cannot_end_the_script(): void
    {
        $this->app->instance(Page::class, new Page(new Settings((array) config('lens'), (array) config('app')), $this->app->make(Requests::class), ['release' => "</script><b>'&\xff"]));
        $this->page('@lensBrowser');
        $html = $this->get('/page')->getContent();
        self::assertSame(1, substr_count($html, '</script>'));
        self::assertStringNotContainsString('<b>', $html);
        self::assertSame("</script><b>'&\u{fffd}", self::data($html)['release']);
    }

    public function test_the_user_is_an_id_and_never_an_address(): void
    {
        $this->page('@lensBrowser');
        self::assertSame('42', self::data($this->actingAs(self::user('42'))->get('/page')->getContent())['user']);
        $html = $this->actingAs(self::user('jane@example.com'))->get('/page')->getContent();
        self::assertStringNotContainsString('jane', $html);
        self::assertArrayNotHasKey('user', self::data($html));
    }

    public function test_a_page_from_a_cache_in_php_gets_what_is_true_now(): void
    {
        // Filled by user 42 and then given to everybody.
        Route::get('/page', static fn (): string => Cache::remember('page', 60, static fn (): string => '<head>' . Blade::render('@lensBrowser') . '</head><p>Hello'));
        $first  = $this->actingAs(self::user('42'))->get('/page')->getContent();
        Auth::forgetGuards();
        $second = $this->get('/page')->getContent();
        $third  = $this->actingAs(self::user('7'))->get('/page')->getContent();
        $traces = array_column($this->messages(), 'trace');
        self::assertCount(3, array_unique($traces));
        self::assertSame($traces, [self::trace($first), self::trace($second), self::trace($third)]);
        self::assertSame(['42', null, '7'], [self::data($first)['user'] ?? null, self::data($second)['user'] ?? null, self::data($third)['user'] ?? null]);
        self::assertStringEndsWith('</script></head><p>Hello', $second);
    }

    /** @return list<array{string, string}> */
    public static function shared(): array
    {
        return [['Cache-Control', 'public, max-age=60'], ['Cache-Control', 's-maxage=60'], ['CDN-Cache-Control', 'max-age=60'], ['Surrogate-Control', 'max-age=60'], ['X-Accel-Expires', '60']];
    }

    #[DataProvider('shared')]
    public function test_a_page_that_others_may_cache_has_nothing_of_one_visitor(string $name, string $value): void
    {
        Route::get('/page', static fn () => response('<head>' . Blade::render('@lensBrowser') . '</head>')->header($name, $value)->header('Content-Length', '1'));
        $response = $this->actingAs(self::user('42'))->get('/page');
        $html     = $response->getContent();
        self::assertStringContainsString('name="sentry-trace" content="">', $html);
        self::assertSame(['dsn', 'environment', 'release'], array_keys(self::data($html)));
        self::assertSame((string) strlen($html), $response->headers->get('Content-Length'));
    }

    public function test_files_and_streams_go_through(): void
    {
        Route::get('/file', static fn () => response()->file(__FILE__, ['Content-Type' => 'text/html']));
        Route::get('/stream', static fn () => response()->stream(static function (): void { echo 'part'; }));
        $this->get('/file')->assertOk();
        self::assertSame('part', $this->get('/stream')->streamedContent());
    }

    public function test_a_view_outside_of_a_request_has_no_trace(): void
    {
        self::assertSame('', self::trace(Blade::render('@lensBrowser')));
    }

    public function test_the_script_can_be_kept_for_a_year_and_is_what_its_address_says(): void
    {
        $file = file_get_contents(__DIR__ . '/../browser/page.js');
        self::assertSame(Script::VERSION, substr(hash('sha256', $file), 0, 8), 'Run sdk/laravel/browser/build.sh');
        $response = $this->get('/lens-browser/page/' . Script::VERSION)->assertOk()->assertHeader('Content-Type', 'text/javascript; charset=utf-8');
        self::assertSame($file, $response->getContent());
        self::assertSame('immutable, max-age=31536000, public', $response->headers->get('Cache-Control'));
        self::assertSame([], $response->headers->getCookies());
        self::assertSame($file, gzdecode($this->get('/lens-browser/page/' . Script::VERSION, ['Accept-Encoding' => 'br, gzip'])->assertHeader('Content-Encoding', 'gzip')->getContent()));
        self::assertStringContainsString('no-cache', $this->get('/lens-browser/page/0ld')->assertOk()->headers->get('Cache-Control'));
        self::assertSame([], $this->messages(), 'Our own pages are not recorded.');
    }

    public function test_only_who_has_the_link_opens_the_test_page(): void
    {
        $this->get('/lens-browser/test')->assertForbidden();
        $this->get(Script::testPath())->assertOk()->assertSee('/lens-browser/test-script', false)->assertSee('/lens-browser/page/' . Script::VERSION, false);
        $this->get('/lens-browser/test-script')->assertOk();
        $link = Script::testPath();
        $this->travel(61)->minutes();
        $this->get($link)->assertForbidden();
    }

    /** @return list<array{array<string, mixed>}> */
    public static function off(): array
    {
        return [[['lens.browser' => false]], [['lens.enabled' => false]], [['app.url' => 'not an address']], [['app.key' => '']]];
    }

    #[DataProvider('off')]
    public function test_off_there_is_nothing(array $setting): void
    {
        $this->setting = $setting;
        $this->refreshApplication();
        self::assertFalse($this->app->bound(Page::class));
        self::assertFalse(Route::has('lens.browser.page'));
        self::assertFalse($this->app->make(Kernel::class)->hasMiddleware(CorrectPage::class));
        self::assertSame('a  b  c', Blade::render('a @lensBrowser b @lensBrowserScript c'));
    }

    public function test_settings_for_a_server(): void
    {
        $settings = self::settings(['browser_origins' => 'https://App.example.com/, http://localhost:5173', 'browser_apis' => 'https://api.example.com']);
        $key      = $settings->key();
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $key);
        self::assertSame("https://{$key}@shop.example.com/lens-browser/1", $settings->dsn());
        self::assertSame(['-http-address', '127.0.0.1:4890', '-http-keys', $key, '-http-origins', 'https://shop.example.com,https://app.example.com,http://localhost:5173'], $settings->flags());
        self::assertSame(['https://api.example.com'], $settings->apis());
        self::assertNotSame($key, self::settings([], ['key' => 'another'])->key());
    }

    public function test_settings_for_a_laptop(): void
    {
        $settings = self::settings(['browser_address' => '0.0.0.0:4891'], ['env' => 'local', 'url' => 'http://localhost']);
        self::assertSame("http://{$settings->key()}@127.0.0.1:4891/1", $settings->dsn());
        self::assertSame(['http://localhost', 'http://127.0.0.1:8000', 'http://localhost:8000'], $settings->origins());
    }

    /** @return list<array{array, array, string}> */
    public static function wrong(): array
    {
        return [
            [[], ['key' => ''], 'APP_KEY'],
            [[], ['url' => 'shop.example.com'], 'APP_URL'],
            [[], ['url' => null], 'APP_URL'],
            [['browser_origins' => 'https://*.example.com'], [], 'LENS_BROWSER_ORIGINS'],
            [['browser_apis' => '/api'], [], 'LENS_BROWSER_APIS'],
            [['browser_address' => '4890'], [], 'LENS_BROWSER_ADDRESS'],
        ];
    }

    /** With these lensd would not start, and then record nothing at all. */
    #[DataProvider('wrong')]
    public function test_lensd_gets_no_settings_that_it_refuses(array $lens, array $app, string $name): void
    {
        $settings = self::settings($lens, $app);
        self::assertStringContainsString($name, (string) $settings->problem());
        self::assertSame([], $settings->flags());
    }

    public function test_the_command_says_what_is_missing(): void
    {
        config(['lens.browser' => false]);
        $this->artisan('lens:browser')->expectsOutputToContain('LENS_BROWSER=true')->assertFailed()->run();
        config(['lens.browser' => true, 'app.url' => 'x']);
        $this->artisan('lens:browser')->expectsOutputToContain('APP_URL is "x"')->assertFailed()->run();
        config(['app.url' => 'https://shop.example.com']);
        $this->artisan('lens:browser')->expectsOutputToContain('lensd does not run')->assertFailed()->run();
    }

    private function page(string $blade): void
    {
        Route::get('/page', static fn (): string => '<head>' . Blade::render($blade) . '</head>');
    }

    private static function settings(array $lens = [], array $app = []): Settings
    {
        return new Settings($lens + ['browser' => true], $app + ['key' => 'k', 'url' => 'https://shop.example.com', 'env' => 'production']);
    }

    private static function data(string $html): array
    {
        self::assertSame(1, preg_match('~<script type="application/json" id="lens-browser">(.*?)</script>~', $html, $found), $html);

        return json_decode($found[1], true, flags: JSON_THROW_ON_ERROR);
    }

    private static function trace(string $html): string
    {
        preg_match('/name="sentry-trace" content="([0-9a-f]{32})?/', $html, $found);

        return $found[1] ?? '';
    }

    private static function user(string $id): User
    {
        return (new class extends User {
            public $incrementing = false;
            protected $keyType = 'string';
        })->forceFill(['id' => $id]);
    }

    private static function sorted(array $keys): array
    {
        sort($keys);

        return $keys;
    }
}
