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
    expect($env)->toContain('TELESCOPE_AI_EMBEDDING_PROVIDER=none')
        ->toContain('TELESCOPE_AI_LLM_DRIVER=none')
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

    expect(lensEnvFile($this->tmp))->toContain('TELESCOPE_AI_EMBEDDING_PROVIDER=none')->toContain('TELESCOPE_AI_LLM_DRIVER=none');
});

// ─── Config defaults when nothing is set ───────────────────────────────────

function lensConfigWith(array $env): array
{
    $keys = ['TELESCOPE_AI_EMBEDDING_PROVIDER', 'TELESCOPE_AI_LLM_DRIVER', 'TELESCOPE_AI_PROVIDER', 'HF_TOKEN', 'HF_API_KEY', 'OPENAI_API_KEY', 'TELESCOPE_AI_API_KEY'];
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

    return [$config['embedding']['provider'], $config['llm']['driver']];
}

it('uses no provider when no AI key is set', function () {
    expect(lensConfigWith([]))->toBe(['none', 'none']);
});

it('keeps working for apps that relied on the old defaults with a key set', function () {
    expect(lensConfigWith(['OPENAI_API_KEY' => 'sk-x']))->toBe(['none', 'openai']);
    expect(lensConfigWith(['HF_TOKEN' => 'hf_x']))->toBe(['huggingface', 'none']);
    expect(lensConfigWith(['TELESCOPE_AI_PROVIDER' => 'groq']))->toBe(['groq', 'groq']);
    expect(lensConfigWith(['TELESCOPE_AI_LLM_DRIVER' => 'anthropic', 'OPENAI_API_KEY' => 'sk-x']))->toBe(['none', 'anthropic']);
});
