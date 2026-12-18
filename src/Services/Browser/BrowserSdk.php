<?php

namespace DevSarto\TelescopeLens\Services\Browser;

use DevSarto\TelescopeLens\Services\Monitor\AppRegistry;
use DevSarto\TelescopeLens\Services\ReleaseResolver;
use DevSarto\TelescopeLens\TelescopeLens;
use Illuminate\Http\Request;

/** What `@lensErrors` prints: the public key and request id for the script, then the script. */
final class BrowserSdk
{
    public const PATH = '/api/v1/ingest/errors';

    public function __construct(
        private readonly AppRegistry $registry,
        private readonly ReleaseResolver $release,
    ) {}

    public function render(Request $request, ?string $nonce = null): string
    {
        $key = $this->key();
        if ($key === null) {
            return '';
        }

        $endpoint = trim((string) config('telescope-lens.browser.endpoint', '')) ?: url(self::PATH);
        $config   = json_encode([
            'key'         => $key,
            'endpoint'    => $endpoint,
            'requestId'   => RequestId::for($request),
            'release'     => $this->release->current(),
            'environment' => app()->environment(),
        ], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        $attr = $nonce !== null && $nonce !== '' ? ' nonce="' . e($nonce) . '"' : '';

        return "<script{$attr}>window.__LENS__={$config};</script>\n<script{$attr}>" . $this->script() . "</script>\n";
    }

    private function key(): ?string
    {
        // On a monitor the key is the application's; an agent prints the key its monitor gave it.
        $key = trim((string) config('telescope-lens.browser.public_key', ''));

        return strlen($key) >= 16 ? $key : null;
    }

    private function script(): string
    {
        return str_replace('</script', '<\/script', (string) file_get_contents(__DIR__ . '/../../../resources/browser/lens.js'));
    }
}
