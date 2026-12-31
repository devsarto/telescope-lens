<?php

use DevSarto\TelescopeLens\Commands\McpInstallCommand;

beforeEach(function () {
    $this->tmp = sys_get_temp_dir() . '/telescope-lens-mcp-' . uniqid();
    mkdir($this->tmp, 0755, true);
});

afterEach(function () {
    // Best-effort cleanup
    if (is_dir($this->tmp)) {
        $iter = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->tmp, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iter as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($this->tmp);
    }
});

it('snippet returns the canonical mcp server shape (non-WSL)', function () {
    $cmd = new McpInstallCommand();
    $cmd->forceWsl(false);
    $snippet = $cmd->snippet('/abs/laravel');

    expect($snippet)->toHaveKey('mcpServers')
        ->and($snippet['mcpServers'])->toHaveKey('telescope-lens');

    $entry = $snippet['mcpServers']['telescope-lens'];
    // Absolute: Claude Code and Claude Desktop start the server in their own folder and ignore cwd.
    expect($entry['args'])->toBe(['/abs/laravel/artisan', 'telescope-lens:mcp-server']);
    expect($entry['cwd'])->toBe('/abs/laravel');
    expect($entry['command'])->not->toBeEmpty();
});

it('snippet returns wsl.exe shape in WSL environment', function () {
    $cmd = new McpInstallCommand();
    $cmd->forceWsl(true);
    $snippet = $cmd->snippet('/home/quattro/myapp');

    $entry = $snippet['mcpServers']['telescope-lens'];
    expect($entry['command'])->toBe('wsl.exe');
    expect($entry['args'][0])->not->toBeEmpty(); // php binary
    expect($entry['args'][1])->toBe('/home/quattro/myapp/artisan');
    expect($entry['args'][2])->toBe('telescope-lens:mcp-server');
    expect($entry)->not->toHaveKey('cwd');
});

it('mergeIntoConfig creates a fresh JSON file when none exists', function () {
    $cmd     = new McpInstallCommand();
    $cmd->forceWsl(false);
    $path    = $this->tmp . '/cursor/mcp.json';
    $snippet = $cmd->snippet('/app');

    $action = $cmd->mergeIntoConfig($path, 'cursor', $snippet);

    expect($action)->toBe('created');
    expect(file_exists($path))->toBeTrue();

    $written = json_decode(file_get_contents($path), true);
    expect($written['mcpServers']['telescope-lens']['args'])
        ->toBe(['/app/artisan', 'telescope-lens:mcp-server']);
});

it('mergeIntoConfig preserves existing servers and creates a backup', function () {
    $cmd  = new McpInstallCommand();
    $cmd->forceWsl(false);
    $path = $this->tmp . '/claude_desktop_config.json';

    file_put_contents($path, json_encode([
        'mcpServers' => [
            'github' => ['command' => 'gh-mcp', 'args' => []],
        ],
        'theme' => 'dark',
    ]));

    $action = $cmd->mergeIntoConfig($path, 'claude-desktop', $cmd->snippet('/app'));

    expect($action)->toBe('updated');

    $written = json_decode(file_get_contents($path), true);
    expect($written['mcpServers'])->toHaveKeys(['github', 'telescope-lens']);
    expect($written['theme'])->toBe('dark');

    // Backup file should exist
    $backups = glob($path . '.bak.*');
    expect($backups)->not->toBeEmpty();
});

it('mergeIntoConfig writes Continue-style nested config', function () {
    $cmd  = new McpInstallCommand();
    $cmd->forceWsl(false);
    $path = $this->tmp . '/.continue/config.json';

    $cmd->mergeIntoConfig($path, 'continue', $cmd->snippet('/app'));

    $written = json_decode(file_get_contents($path), true);
    expect($written)
        ->toHaveKey('experimental.modelContextProtocolServer')
        ->and($written['experimental']['modelContextProtocolServer']['transport']['type'])
        ->toBe('stdio');
    // Also keeps the standard map so newer Continue versions still work
    expect($written['mcpServers']['telescope-lens'])->not->toBeEmpty();
});

it('mergeIntoConfig preserves existing opencode config when adding telescope-lens', function () {
    $cmd  = new McpInstallCommand();
    $cmd->forceWsl(false);
    $path = $this->tmp . '/opencode/config.json';
    mkdir(dirname($path), 0755, true);

    // Simulate an existing opencode config with another MCP server and user settings
    file_put_contents($path, json_encode([
        'mcp' => [
            'context7' => ['type' => 'local', 'enabled' => true, 'command' => ['npx', '-y', '@upstash/context7-mcp']],
        ],
        'theme'  => 'dracula',
        'model'  => 'anthropic/claude-sonnet-4-5',
    ]));

    $action = $cmd->mergeIntoConfig($path, 'opencode', $cmd->snippet('/app'));

    expect($action)->toBe('updated');

    $written = json_decode(file_get_contents($path), true);

    // Existing server and settings are untouched
    expect($written['mcp'])->toHaveKeys(['context7', 'telescope-lens']);
    expect($written['theme'])->toBe('dracula');
    expect($written['model'])->toBe('anthropic/claude-sonnet-4-5');

    // Our entry uses the correct opencode schema (additionalProperties: false)
    $tl = $written['mcp']['telescope-lens'];
    expect($tl['type'])->toBe('local');
    expect($tl['enabled'])->toBeTrue();
    expect($tl['command'])->toBeArray();
    expect(end($tl['command']))->toBe('telescope-lens:mcp-server');
    // Must use absolute artisan path (no cwd support in opencode)
    $artisanArg = $tl['command'][1] ?? '';
    expect($artisanArg)->toEndWith('/artisan');
    expect($artisanArg)->toStartWith('/');
    // Timeout must be set (Laravel bootstrap > default 5 s)
    expect($tl['timeout'])->toBe(30000);
    // No stale/invalid fields
    expect($tl)->not->toHaveKey('args');
    expect($tl)->not->toHaveKey('env');
    expect($tl)->not->toHaveKey('cwd');

    // Backup must exist
    expect(glob($path . '.bak.*'))->not->toBeEmpty();
});

it('mergeIntoConfig strips stale args/env keys from old opencode telescope-lens entry', function () {
    $cmd  = new McpInstallCommand();
    $cmd->forceWsl(false);
    $path = $this->tmp . '/opencode-stale/config.json';
    mkdir(dirname($path), 0755, true);

    // Simulate config written by an old version of the package that had wrong keys
    file_put_contents($path, json_encode([
        '$schema' => 'https://opencode.ai/config.json',
        'mcp' => [
            'telescope-lens' => [
                'type'    => 'local',
                'enabled' => true,
                'command' => ['/usr/bin/php8.3', 'artisan', 'telescope-lens:mcp-server'],
                'args'    => ['artisan', 'telescope-lens:mcp-server'],   // stale
                'env'     => [],                                          // stale
            ],
        ],
    ]));

    $cmd->mergeIntoConfig($path, 'opencode', $cmd->snippet('/app'));

    $written = json_decode(file_get_contents($path), true);
    $tl = $written['mcp']['telescope-lens'];

    expect($tl)->not->toHaveKey('args');
    expect($tl)->not->toHaveKey('env');
    expect($tl['timeout'])->toBe(30000);
    // artisan must be absolute path now
    expect($tl['command'][1])->toEndWith('/artisan');
});

it('mergeIntoConfig preserves existing VS Code copilot config when adding telescope-lens', function () {
    $cmd  = new McpInstallCommand();
    $cmd->forceWsl(false); // test non-WSL path (global user mcp.json)
    // Use a path that mirrors the real Linux VS Code data-dir layout in our temp dir
    $path = $this->tmp . '/.config/Code/User/mcp.json';
    mkdir(dirname($path), 0755, true);

    // Simulate an existing VS Code mcp.json with another server
    file_put_contents($path, json_encode([
        'servers' => [
            'github' => ['type' => 'http', 'url' => 'https://api.githubcopilot.com/mcp'],
        ],
    ]));

    $action = $cmd->mergeIntoConfig($path, 'copilot', $cmd->snippet('/app'));

    expect($action)->toBe('updated');

    $written = json_decode(file_get_contents($path), true);

    // Both servers present
    expect($written['servers'])->toHaveKeys(['github', 'telescope-lens']);

    // Existing server untouched
    expect($written['servers']['github']['url'])->toBe('https://api.githubcopilot.com/mcp');

    // Our entry uses the standard VS Code mcp.json shape (no type field for local stdio)
    $tl = $written['servers']['telescope-lens'];
    expect($tl)->toHaveKeys(['command', 'args', 'cwd']);
    expect($tl)->not->toHaveKey('type');
    expect($tl['args'])->toBe(['/app/artisan', 'telescope-lens:mcp-server']);
});

it('mergeIntoConfig copilot WSL uses wsl.exe command in workspace .vscode/mcp.json', function () {
    $cmd  = new McpInstallCommand();
    $cmd->forceWsl(true);
    $path = $this->tmp . '/project/.vscode/mcp.json';
    mkdir(dirname($path), 0755, true);

    // Existing workspace mcp.json with another server (laravel-boost pattern)
    file_put_contents($path, json_encode([
        'servers' => [
            'laravel-boost' => ['command' => 'wsl.exe', 'args' => ['/usr/bin/php8.3', '/home/quattro/project/artisan', 'boost:mcp']],
        ],
    ]));

    $action = $cmd->mergeIntoConfig($path, 'copilot', $cmd->snippet('/home/quattro/project'));

    expect($action)->toBe('updated');

    $written = json_decode(file_get_contents($path), true);
    expect($written['servers'])->toHaveKeys(['laravel-boost', 'telescope-lens']);

    $tl = $written['servers']['telescope-lens'];
    expect($tl['command'])->toBe('wsl.exe');
    expect($tl['args'][2])->toBe('telescope-lens:mcp-server');
    expect($tl)->not->toHaveKey('cwd'); // no cwd for wsl.exe entries
});

it('vscodeMcpPath returns the correct data-dir default for fresh installs (non-WSL)', function () {
    $cmd  = new McpInstallCommand();
    $cmd->forceWsl(false);
    $home = $this->tmp . '/fakehome';
    mkdir($home, 0755, true);

    $path = $cmd->vscodeMcpPath($home);

    // On Linux (CI) the path must point into ~/.config/Code/User/, NOT ~/.vscode/
    if (PHP_OS_FAMILY === 'Darwin') {
        expect($path)->toBe($home . '/Library/Application Support/Code/User/mcp.json');
    } else {
        expect($path)->toBe($home . '/.config/Code/User/mcp.json');
    }
    expect($path)->not->toContain('/.vscode/');
});

it('vscodeMcpPath returns workspace .vscode/mcp.json in WSL environment', function () {
    $cmd  = new McpInstallCommand();
    $cmd->forceWsl(true);
    $path = $cmd->vscodeMcpPath('/any/home');
    expect($path)->toEndWith('.vscode/mcp.json');
});

it('vscodeMcpPath returns an existing file when one is present (non-WSL)', function () {
    $cmd  = new McpInstallCommand();
    $cmd->forceWsl(false);
    $home = $this->tmp . '/fakehome';
    // Create a pre-existing stable config
    $existing = $home . '/.config/Code/User/mcp.json';
    mkdir(dirname($existing), 0755, true);
    file_put_contents($existing, '{}');

    expect($cmd->vscodeMcpPath($home))->toBe($existing);
});

it('mergeIntoConfig writes copilot-cli mcpServers to ~/.copilot/mcp-config.json', function () {
    $cmd  = new McpInstallCommand();
    $cmd->forceWsl(true); // WSL: snippet has wsl.exe format; copilot-cli must unwrap to native Linux PHP
    $path = $this->tmp . '/.copilot/mcp-config.json';

    $cmd->mergeIntoConfig($path, 'copilot-cli', $cmd->snippet('/home/quattro/myapp'));

    $written = json_decode(file_get_contents($path), true);
    $tl = $written['mcpServers']['telescope-lens'];

    // Must use native Linux PHP binary, NOT wsl.exe
    expect($tl['command'])->not->toBe('wsl.exe');
    expect($tl['command'])->not->toBeEmpty();
    // args must be [/abs/artisan, telescope-lens:mcp-server]
    expect($tl['args'][0])->toEndWith('/artisan');
    expect($tl['args'][1])->toBe('telescope-lens:mcp-server');
    // No cwd — copilot-cli doesn't support it
    expect($tl)->not->toHaveKey('cwd');
});

it('mergeIntoConfig copilot-cli preserves existing servers when updating', function () {
    $cmd  = new McpInstallCommand();
    $cmd->forceWsl(false);
    $path = $this->tmp . '/.copilot/mcp-config.json';
    mkdir(dirname($path), 0755, true);

    file_put_contents($path, json_encode([
        'mcpServers' => [
            'context7' => ['command' => 'npx', 'args' => ['-y', '@upstash/context7-mcp@latest']],
        ],
    ]));

    $cmd->mergeIntoConfig($path, 'copilot-cli', $cmd->snippet('/app'));

    $written = json_decode(file_get_contents($path), true);
    expect($written['mcpServers'])->toHaveKeys(['context7', 'telescope-lens']);
    expect($written['mcpServers']['context7']['command'])->toBe('npx');
});

it('mergeIntoConfig refuses to overwrite a non-object JSON file', function () {
    $cmd  = new McpInstallCommand();
    $cmd->forceWsl(false);
    $path = $this->tmp . '/broken.json';
    file_put_contents($path, '"a string, not an object"');

    expect(fn () => $cmd->mergeIntoConfig($path, 'cursor', $cmd->snippet('/app')))
        ->toThrow(RuntimeException::class, 'is not a JSON object');
});

it('mergeIntoConfig leaves a file it cannot parse exactly as it was', function (string $raw) {
    $cmd  = new McpInstallCommand();
    $cmd->forceWsl(false);
    $path = $this->tmp . '/mcp.json';
    file_put_contents($path, $raw);

    expect(fn () => $cmd->mergeIntoConfig($path, 'cursor', $cmd->snippet('/app')))
        ->toThrow(RuntimeException::class, 'was not changed');
    expect(file_get_contents($path))->toBe($raw)
        ->and(glob($path . '.bak.*'))->toBe([]);
})->with([
    'comments'       => ["{\n  // my servers\n  \"mcpServers\": {\"github\": {\"command\": \"gh-mcp\"}}\n}"],
    'trailing comma' => ['{"mcpServers": {"github": {"command": "gh-mcp"},}}'],
    'half edited'    => ['{"mcpServers": {"github": {'],
    'a servers list' => ['{"mcpServers": ["github"]}'],
]);

it('mergeIntoConfig keeps empty objects, numbers and text as they were', function (string $client) {
    $cmd  = new McpInstallCommand();
    $cmd->forceWsl(false);
    $path = $this->tmp . '/settings.json';
    file_put_contents($path, '{"projects":{},"list":[],"cost":1.0,"name":"مرحبا","mcpServers":{"a":{"env":{}}}}');

    $cmd->mergeIntoConfig($path, $client, $cmd->snippet('/app'));

    $written = json_decode(file_get_contents($path));
    expect($written->projects)->toBeInstanceOf(stdClass::class)
        ->and($written->list)->toBe([])
        ->and($written->cost)->toBe(1.0)
        ->and($written->mcpServers->a->env)->toBeInstanceOf(stdClass::class)
        ->and(file_get_contents($path))->toContain('مرحبا');
})->with(['claude-code', 'cursor', 'continue', 'opencode', 'copilot', 'copilot-cli']);

it('mergeIntoConfig updates its own entry and keeps the env the user added to it', function () {
    $cmd  = new McpInstallCommand();
    $cmd->forceWsl(false);
    $path = $this->tmp . '/.claude.json';
    file_put_contents($path, '{"mcpServers":{"telescope-lens":{"command":"php","args":["artisan","telescope-lens:mcp-server","--old"],"env":{"APP_ENV":"local"}}}}');

    $cmd->mergeIntoConfig($path, 'claude-code', $cmd->snippet('/app'));

    $entry = json_decode(file_get_contents($path), true)['mcpServers']['telescope-lens'];
    expect($entry['args'])->toBe(['/app/artisan', 'telescope-lens:mcp-server'])
        ->and($entry['env'])->toBe(['APP_ENV' => 'local']);
});

it('backs up with the permissions of the original, which can hold API keys', function (string $file, string $client) {
    $cmd  = new McpInstallCommand();
    $cmd->forceWsl(false);
    $path = $this->tmp . '/' . $file;
    file_put_contents($path, $client === 'codex' ? "model = \"x\"\n" : '{}');
    chmod($path, 0600);

    $cmd->mergeIntoConfig($path, $client, $cmd->snippet('/app'));

    expect(fileperms(glob($path . '.bak.*')[0]) & 0777)->toBe(0600)
        ->and(fileperms($path) & 0777)->toBe(0600);
})->with([['.claude.json', 'claude-code'], ['config.toml', 'codex']])->skipOnWindows();

it('mergeIntoConfig writes codex TOML with native PHP path and absolute artisan', function () {
    $cmd  = new McpInstallCommand();
    $cmd->forceWsl(true); // WSL snippet — codex must still use native Linux PHP, not wsl.exe
    $path = $this->tmp . '/codex/config.toml';

    $cmd->mergeIntoConfig($path, 'codex', $cmd->snippet('/home/quattro/myapp'));

    $content = file_get_contents($path);
    expect($content)->toContain('[mcp_servers.telescope-lens]');
    expect($content)->not->toContain('wsl.exe');
    expect($content)->toContain('/myapp/artisan');
    expect($content)->toContain('telescope-lens:mcp-server');
    expect($content)->toContain('type    = "stdio"');
});

it('mergeIntoConfig codex TOML preserves existing sections and replaces telescope-lens', function () {
    $cmd  = new McpInstallCommand();
    $cmd->forceWsl(false);
    $path = $this->tmp . '/codex/config.toml';
    mkdir(dirname($path), 0755, true);

    // Simulate existing config with another server and a stale telescope-lens entry
    file_put_contents($path, implode("\n", [
        '[mcp_servers.code-review-graph]',
        'command = "uvx"',
        'args = ["code-review-graph", "serve"]',
        'type = "stdio"',
        '',
        '[mcp_servers.telescope-lens]',
        'command = "/usr/bin/php8.2"',   // stale: old PHP version
        'args    = ["/old/artisan", "telescope-lens:mcp-server"]',
        'type    = "stdio"',
        '',
    ]));

    $cmd->mergeIntoConfig($path, 'codex', $cmd->snippet('/home/quattro/newapp'));

    $content = file_get_contents($path);
    // code-review-graph must be preserved
    expect($content)->toContain('[mcp_servers.code-review-graph]');
    expect($content)->toContain('uvx');
    // telescope-lens entry must be updated, not duplicated
    expect(substr_count($content, '[mcp_servers.telescope-lens]'))->toBe(1);
    expect($content)->toContain('/newapp/artisan');
    expect($content)->not->toContain('/old/artisan');
});



it('--print mode emits a JSON snippet without writing files', function () {
    $exit = Illuminate\Support\Facades\Artisan::call(
        'telescope-lens:mcp-install',
        ['--print' => true, '--cwd' => '/proj']
    );
    expect($exit)->toBe(0);

    $output = Illuminate\Support\Facades\Artisan::output();
    $json   = json_decode(trim($output), true);

    expect($json)->toHaveKey('mcpServers');
    $entry = $json['mcpServers']['telescope-lens'];
    expect($entry)->toHaveKey('command');
    // In WSL the artisan path is absolute inside args; outside WSL cwd is set.
    $hasAbsoluteArtisan = isset($entry['args'][1]) && str_ends_with($entry['args'][1], '/artisan');
    $hasCwd             = isset($entry['cwd']) && $entry['cwd'] === '/proj';
    expect($hasAbsoluteArtisan || $hasCwd)->toBeTrue();
});
