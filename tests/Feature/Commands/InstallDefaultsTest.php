<?php

/**
 * Installing chooses no AI provider for you, and an app with no AI keys never
 * tries to reach one.
 */

beforeEach(function () {
    app()->register(\Laravel\Telescope\TelescopeServiceProvider::class);
    $this->tmp = sys_get_temp_dir() . '/lens-install-' . uniqid();
    mkdir($this->tmp . '/config', 0755, true);
    mkdir($this->tmp . '/resources/views', 0755, true);
    mkdir($this->tmp . '/database/migrations', 0755, true);
    file_put_contents($this->tmp . '/.env', "APP_NAME=Shop\n");
    $this->originalBase = app()->basePath();
    app()->setBasePath($this->tmp);
});

afterEach(function () {
    app()->setBasePath($this->originalBase);
    (new Illuminate\Filesystem\Filesystem())->deleteDirectory($this->tmp);
});

function lensEnvFile(string $dir): string
{
    return (string) file_get_contents($dir . '/.env');
}

it('turns AI and MCP off when you just accept the defaults', function () {
    $this->artisan('telescope-lens:install')
        ->expectsConfirmation('Inject AI search into the default Telescope UI?', 'yes')
        ->expectsConfirmation('Run database migrations?', 'yes')
        ->expectsConfirmation('Set up AI features now?', 'no')
        ->expectsConfirmation('Wire the MCP server into your AI coding CLI now?', 'no')
        ->assertSuccessful();

    $env = lensEnvFile($this->tmp);
    expect($env)->toContain('TELESCOPE_LENS_EMBEDDING_PROVIDER=none')
        ->toContain('TELESCOPE_LENS_LLM_DRIVER=none')
        ->not->toContain('TELESCOPE_VECTOR_STORE')
        ->not->toContain('OPENAI');
});

it('pre-selects "no" for AI and MCP, and "none" for every provider', function () {
    $install = (string) file_get_contents(__DIR__ . '/../../../src/Commands/InstallCommand.php');
    $wizard  = (string) file_get_contents(__DIR__ . '/../../../src/Commands/Concerns/HasAiProviderWizard.php');

    expect($install)->toMatch("/confirm\\('Set up AI features now\\?', default: false/")
        ->toMatch("/confirm\\('Wire the MCP server into your AI coding CLI now\\?', default: false/");

    preg_match_all("/label: '(Embedding provider\\?|LLM for[^']*)'.*?default: '([a-z]+)'/s", $wizard, $m, PREG_SET_ORDER);
    expect(count($m))->toBe(2);
    foreach ($m as [, $label, $default]) {
        expect($default)->toBe('none', "{$label} should default to none");
    }
});

it('keeps AI providers that are already set', function () {
    file_put_contents($this->tmp . '/.env', "APP_NAME=Shop\nTELESCOPE_AI_PROVIDER=openai\nOPENAI_API_KEY=sk-test\n");

    $this->artisan('telescope-lens:install')
        ->expectsConfirmation('Inject AI search into the default Telescope UI?', 'no')
        ->expectsConfirmation('Run database migrations?', 'no')
        ->expectsConfirmation('Wire the MCP server into your AI coding CLI now?', 'no')
        ->assertSuccessful();

    expect(lensEnvFile($this->tmp))->not->toContain('=none');
});

it('installs without questions, AI or MCP with --quick', function () {
    $this->artisan('telescope-lens:install', ['--quick' => true])->assertSuccessful();

    expect(lensEnvFile($this->tmp))->toContain('TELESCOPE_LENS_EMBEDDING_PROVIDER=none')->toContain('TELESCOPE_LENS_LLM_DRIVER=none');
});

// ─── Config defaults when nothing is set ───────────────────────────────────

function lensConfigWith(array $env): array
{
    $keys = ['TELESCOPE_AI_EMBEDDING_PROVIDER', 'TELESCOPE_AI_LLM_DRIVER', 'TELESCOPE_AI_PROVIDER', 'TELESCOPE_AI_API_KEY',
        'TELESCOPE_LENS_EMBEDDING_PROVIDER', 'TELESCOPE_LENS_LLM_DRIVER', 'TELESCOPE_LENS_PROVIDER', 'TELESCOPE_LENS_API_KEY',
        'TELESCOPE_LENS_ROUTE_PRODUCTION', 'TELESCOPE_AI_ROUTE_PRODUCTION', 'HF_TOKEN', 'HF_API_KEY', 'OPENAI_API_KEY'];
    $saved = [];
    foreach ($keys as $k) {
        $saved[$k] = [getenv($k), $_ENV[$k] ?? null, $_SERVER[$k] ?? null];
        putenv($k);
        unset($_ENV[$k], $_SERVER[$k]);
    }
    foreach ($env as $k => $v) {
        putenv("{$k}={$v}");
        $_ENV[$k] = $_SERVER[$k] = $v;
    }

    try {
        $config = require __DIR__ . '/../../../config/telescope-lens.php';
    } finally {
        foreach ($saved as $k => [$g, $e, $s]) {
            $g === false ? putenv($k) : putenv("{$k}={$g}");
            $e === null ? (function () use ($k) { unset($_ENV[$k]); })() : $_ENV[$k] = $e;
            $s === null ? (function () use ($k) { unset($_SERVER[$k]); })() : $_SERVER[$k] = $s;
        }
    }

    return [$config['embedding']['provider'], $config['llm']['driver'], 'route_production' => $config['route']['production_enabled'] ?? null];
}

function lensProviders(array $env): array
{
    return array_slice(lensConfigWith($env), 0, 2);
}

it('uses no provider when no AI key is set', function () {
    expect(lensProviders([]))->toBe(['none', 'none']);
});

it('does not turn AI on because the app holds a provider key for itself', function () {
    expect(lensProviders(['OPENAI_API_KEY' => 'sk-x']))->toBe(['none', 'none']);
    expect(lensProviders(['HF_TOKEN' => 'hf_x']))->toBe(['none', 'none']);
    expect(lensProviders(['HF_API_KEY' => 'hf_x', 'OPENAI_API_KEY' => 'sk-x']))->toBe(['none', 'none']);
});

it('uses the providers chosen for it, under either prefix', function () {
    expect(lensProviders(['TELESCOPE_LENS_PROVIDER' => 'groq']))->toBe(['groq', 'groq']);
    expect(lensProviders(['TELESCOPE_AI_PROVIDER' => 'groq']))->toBe(['groq', 'groq']);
    expect(lensProviders(['TELESCOPE_AI_LLM_DRIVER' => 'anthropic', 'OPENAI_API_KEY' => 'sk-x']))->toBe(['none', 'anthropic']);
    expect(lensProviders(['TELESCOPE_LENS_API_KEY' => 'sk-x']))->toBe(['none', 'openai']);
    expect(lensProviders(['TELESCOPE_AI_API_KEY' => 'sk-x']))->toBe(['none', 'openai']);
});

it('prefers the TELESCOPE_LENS_ name when both are set', function () {
    expect(lensProviders(['TELESCOPE_LENS_LLM_DRIVER' => 'ollama', 'TELESCOPE_AI_LLM_DRIVER' => 'openai']))->toBe(['none', 'ollama']);
    expect(lensConfigWith(['TELESCOPE_AI_ROUTE_PRODUCTION' => 'true'])['route_production'])->toBeTrue();
    expect(lensConfigWith(['TELESCOPE_LENS_ROUTE_PRODUCTION' => 'false', 'TELESCOPE_AI_ROUTE_PRODUCTION' => 'true'])['route_production'])->toBeFalse();
});

it('says how to opt in when the app has a key but no provider is chosen', function () {
    config(['telescope-lens.llm.driver' => 'none', 'telescope-lens.llm.openai.api_key' => 'sk-x',
        'telescope-lens.embedding.provider' => 'none', 'telescope-lens.embedding.hf_api_key' => 'hf_x']);

    expect(\DevSarto\TelescopeLens\Support\LlmAvailability::unavailableReason())->toContain('TELESCOPE_LENS_LLM_DRIVER=openai')
        ->and(\DevSarto\TelescopeLens\Support\EmbeddingAvailability::unavailableReason())->toContain('TELESCOPE_LENS_EMBEDDING_PROVIDER=huggingface');

    $this->artisan('telescope-lens:status')->expectsOutputToContain('TELESCOPE_LENS_LLM_DRIVER=openai');
});

it('renames an older TELESCOPE_AI_ line instead of adding a second one', function () {
    file_put_contents($this->tmp . '/.env', "APP_NAME=Shop\nTELESCOPE_AI_LLM_DRIVER=openai\nTELESCOPE_AI_QUERY_PROCESSING=true\n");

    $this->artisan('telescope-lens:configure', ['--llm' => true])
        ->expectsQuestion('LLM for query understanding and root cause?', 'none')
        ->assertSuccessful();

    expect(lensEnvFile($this->tmp))->toContain("TELESCOPE_LENS_LLM_DRIVER=none\nTELESCOPE_LENS_QUERY_PROCESSING=false")
        ->not->toContain('TELESCOPE_AI_');
});

// ─── A config published before 1.2 ─────────────────────────────────────────

function publishOldConfig(string $dir): void
{
    // The shape 1.1.1 published: only TELESCOPE_AI_* names, and AI on from an app's own key.
    file_put_contents($dir . '/config/telescope-lens.php', <<<'PHP'
<?php
return [
    'embedding' => ['provider' => env('TELESCOPE_AI_EMBEDDING_PROVIDER', env('TELESCOPE_AI_PROVIDER', env('HF_TOKEN') ? 'huggingface' : 'none'))],
    'llm' => ['driver' => env('TELESCOPE_AI_LLM_DRIVER', env('TELESCOPE_AI_PROVIDER', env('OPENAI_API_KEY') ? 'openai' : 'none'))],
];
PHP);
}

it('writes the names an older published config reads, so choosing none still turns AI off', function () {
    publishOldConfig($this->tmp);
    file_put_contents($this->tmp . '/.env', "APP_NAME=Shop\nOPENAI_API_KEY=sk-x\nTELESCOPE_AI_LLM_DRIVER=openai\n");

    $this->artisan('telescope-lens:configure', ['--llm' => true])
        ->expectsQuestion('LLM for query understanding and root cause?', 'none')
        ->assertSuccessful();

    expect(lensEnvFile($this->tmp))->toContain('TELESCOPE_AI_LLM_DRIVER=none')
        ->not->toContain('TELESCOPE_LENS_LLM_DRIVER');

    putenv('TELESCOPE_AI_LLM_DRIVER=none');
    putenv('OPENAI_API_KEY=sk-x');
    try {
        expect((require $this->tmp . '/config/telescope-lens.php')['llm']['driver'])->toBe('none');
    } finally {
        putenv('TELESCOPE_AI_LLM_DRIVER');
        putenv('OPENAI_API_KEY');
    }
});

it('warns about a config published before 1.2', function () {
    publishOldConfig($this->tmp);

    $this->artisan('telescope-lens:status')->expectsOutputToContain('published before 1.2');
    $this->artisan('telescope-lens:install', ['--quick' => true])->expectsOutputToContain('from before 1.2')->assertSuccessful();

    expect(lensEnvFile($this->tmp))->toContain('TELESCOPE_AI_LLM_DRIVER=none')->not->toContain('TELESCOPE_LENS_LLM_DRIVER');
});

it('makes no call when no embedding provider is chosen, whatever keys the app holds', function () {
    config(['telescope-lens.embedding.provider' => 'none', 'telescope-lens.embedding.hf_api_key' => 'hf_x']);

    expect(fn () => (new \DevSarto\TelescopeLens\Services\Embedder())->embed('anything'))
        ->toThrow(RuntimeException::class, 'No embedding provider is chosen');
});

