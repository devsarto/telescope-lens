<?php

namespace Lens\Laravel\Console;

use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Lens\Laravel\Browser\Script;
use Lens\Laravel\Browser\Settings;
use Lens\Laravel\Program\Lensd;
use Throwable;

/** Follows an error on its way from a page to lensd, and stops at the first thing that is missing. Changes nothing. */
final class BrowserCommand extends Command
{
    protected $signature = 'lens:browser';

    protected $description = 'Say what is missing for errors from browsers, and make a link to a page that sends a test error';

    /** An envelope of Sentry with nothing in it: lensd checks the key and the page, and stores nothing. */
    private const NOTHING = "{}\n";

    public function handle(): int
    {
        try {
            return $this->check(Settings::current(), Lensd::current()) ? self::SUCCESS : self::FAILURE;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function check(Settings $settings, Lensd $lensd): bool
    {
        if (! $this->isReady($settings) || ! $this->runs($lensd) || ! $this->listens($settings) || ! $this->isPassedOn($settings)) {
            return false;
        }
        $this->sayWhatPagesNeed($settings);
        $this->sayHowToTest($settings);

        return true;
    }

    private function isReady(Settings $settings): bool
    {
        if (! config('lens.enabled') || ! $settings->isWanted()) {
            return $this->missing(config('lens.enabled') ? 'Errors from browsers are off.' : 'Lens is off.',
                'Set ' . (config('lens.enabled') ? 'LENS_BROWSER' : 'LENS_ENABLED') . '=true in .env, run "php artisan config:cache" if you use it, and then "php artisan lens:install".');
        }
        if (($problem = $settings->problem()) !== null) {
            return $this->missing('The settings are not right.', $problem);
        }
        if (! Script::hasRoutes()) {
            return $this->missing('The routes were cached before this was turned on.', 'Run: php artisan route:cache');
        }
        $this->info('It is on. Pages that may send: ' . implode(', ', $settings->origins()));

        return true;
    }

    private function runs(Lensd $lensd): bool
    {
        if (($problem = $lensd->problem()) !== null) {
            return $this->missing('lensd cannot be looked at as this user.', $problem);
        }
        if (! $lensd->isRunning()) {
            return $this->missing('lensd does not run.', 'On a laptop: php artisan lens:start. On a server this shows what can keep it running: php artisan lens:install --start-with=systemd');
        }
        $process = $lensd->process();
        if ($process !== null && ! $lensd->isCurrent($process)) {
            return $this->missing('lensd runs with other settings than those of now.', 'Run: php artisan lens:install. If you started it in a terminal, stop it there with Ctrl+C and start it again.');
        }
        $this->info('lensd runs.');

        return true;
    }

    private function listens(Settings $settings): bool
    {
        $address = $settings->direct();
        try {
            [$status, $text] = $this->answer($address, $settings);
        } catch (ConnectionException) {
            return $this->missing("Nothing answers at {$address}.", 'Another program had that port when lensd started, and lensd tries it again every 10 seconds. Or lensd is in another container: then set LENS_BROWSER_ADDRESS to where it is.');
        }
        if ($status !== 200 || $text !== '{}') {
            return $this->missing("What answers at {$address} is not the lensd of this application: {$status} {$this->short($text)}", 'Choose another port in .env, such as LENS_BROWSER_ADDRESS=127.0.0.1:4891, and run: php artisan lens:install');
        }
        $this->info("lensd takes errors at {$address}.");

        return true;
    }

    private function isPassedOn(Settings $settings): bool
    {
        if ($settings->isDirect()) {
            $this->info('APP_ENV is local, so pages send to that address themselves, and no nginx is needed.');

            return true;
        }
        $address = $settings->base();
        try {
            [$status, $text, $location] = $this->answer($address, $settings);
        } catch (ConnectionException $e) {
            // Many servers cannot open their own public address, and a certificate can be one that only browsers here know.
            $this->warn("This server could not open {$address}: {$this->short($e->getMessage())}");
            $this->line('  A browser perhaps can: the test below shows it. If it does not work there either, the server in front needs these lines:');
            $this->showNginx($settings);

            return true;
        }
        if ($status === 200 && $text === '{}') {
            $this->info("{$address} is passed on to lensd.");

            return true;
        }
        if ($location !== '') {
            return $this->missing("{$address} leads to {$location}.", 'A page cannot follow that. Set APP_URL to the address that people end up at.');
        }
        if ($status >= 500) {
            return $this->missing("{$address} answered {$status}: the server in front does not reach lensd.", "It must pass it on to {$settings->direct()}. If it runs in another container, that is not the same 127.0.0.1.");
        }
        $this->missing("{$address} is not passed on to lensd: the answer was {$status}.", 'Put this in the server block of ' . $settings->application() . ', and reload nginx:');
        $this->showNginx($settings);

        return false;
    }

    /** @return array{int, string, string} the status, the text, and where it leads to */
    private function answer(string $base, Settings $settings): array
    {
        // Not the application's own client, whose requests Lens records and the application can change.
        $response = (new Factory)->connectTimeout(3)->timeout(10)->withoutRedirecting()
            ->withHeaders(['Origin' => $settings->application()])->withBody(self::NOTHING, 'text/plain;charset=UTF-8')
            ->post("{$base}/api/1/envelope/?sentry_version=7&sentry_key={$settings->key()}");

        return [$response->status(), $response->body(), $response->header('Location')];
    }

    private function missing(string $what, string $do): bool
    {
        $this->error($what);
        $this->line("  {$do}");

        return false;
    }

    private function short(string $text): string
    {
        return mb_strimwidth(trim((string) preg_replace('/\s+/', ' ', strip_tags($text))), 0, 120, '...');
    }

    private function showNginx(Settings $settings): void
    {
        $path = '/' . Settings::PATH . '/api/';
        $this->newLine();
        $this->line(<<<TEXT
            location ^~ {$path} {
                proxy_pass {$settings->direct()}/api/;
                proxy_set_header X-Forwarded-For \$remote_addr;
                client_max_body_size 2m;
                access_log off;
            }
            TEXT);
        $this->newLine();
    }

    private function sayWhatPagesNeed(Settings $settings): void
    {
        $this->newLine();
        $this->line('In the <head> of a page, before other scripts, when its JavaScript is not built:');
        $this->line('  @lensBrowserScript');
        $this->line('When it is built, with Vite: run "npm install @sentry/browser@^11.30", write @lensBrowser in the <head>, and this as the first line of resources/js/app.js:');
        $this->line("  import '../../vendor/devsarto/telescope-lens/sdk/laravel/browser/lens.js';");
        if ($settings->others() === []) {
            return;
        }
        $targets = json_encode([...$settings->apis(), ...array_values(array_diff($settings->origins(), $settings->others()))], JSON_UNESCAPED_SLASHES);
        $this->line('For ' . implode(', ', $settings->others()) . ', whose pages this application does not make:');
        $this->line(<<<TEXT
              import { browserTracingIntegration, init } from '@sentry/browser';
              init({
                  dsn: '{$settings->dsn()}',
                  environment: '{$this->laravel->environment()}',
                  integrations: [browserTracingIntegration()],
                  tracePropagationTargets: {$targets},
              });
            TEXT);
    }

    private function sayHowToTest(Settings $settings): void
    {
        $this->newLine();
        $this->line('To send a test error, open this in a browser. The link works for an hour:');
        $this->line('  ' . $settings->application() . Script::testPath());
        if ($settings->isDirect()) {
            $this->line('With "php artisan serve" put http://127.0.0.1:8000 in front instead.');
        }
    }
}
