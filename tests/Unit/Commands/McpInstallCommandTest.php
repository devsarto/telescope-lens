<?php

use DevSarto\TelescopeSarto\Commands\McpInstallCommand;

beforeEach(function () {
    $this->tmp = sys_get_temp_dir() . '/telescope-sarto-mcp-' . uniqid();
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

it('snippet returns the canonical mcp server shape', function () {
    $cmd     = new McpInstallCommand();
    $snippet = $cmd->snippet('/abs/laravel');

    expect($snippet)->toHaveKey('mcpServers')
        ->and($snippet['mcpServers'])->toHaveKey('telescope-sarto');

    $entry = $snippet['mcpServers']['telescope-sarto'];
    expect($entry['args'])->toBe(['artisan', 'telescope-sarto:mcp-server']);
    expect($entry['cwd'])->toBe('/abs/laravel');
    expect($entry['command'])->not->toBeEmpty();
});

it('mergeIntoConfig creates a fresh JSON file when none exists', function () {
    $cmd     = new McpInstallCommand();
    $path    = $this->tmp . '/cursor/mcp.json';
    $snippet = $cmd->snippet('/app');

    $action = $cmd->mergeIntoConfig($path, 'cursor', $snippet);

    expect($action)->toBe('created');
    expect(file_exists($path))->toBeTrue();

    $written = json_decode(file_get_contents($path), true);
    expect($written['mcpServers']['telescope-sarto']['args'])
        ->toBe(['artisan', 'telescope-sarto:mcp-server']);
});

it('mergeIntoConfig preserves existing servers and creates a backup', function () {
    $cmd  = new McpInstallCommand();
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
    expect($written['mcpServers'])->toHaveKeys(['github', 'telescope-sarto']);
    expect($written['theme'])->toBe('dark');

    // Backup file should exist
    $backups = glob($path . '.bak.*');
    expect($backups)->not->toBeEmpty();
});

it('mergeIntoConfig writes Continue-style nested config', function () {
    $cmd  = new McpInstallCommand();
    $path = $this->tmp . '/.continue/config.json';

    $cmd->mergeIntoConfig($path, 'continue', $cmd->snippet('/app'));

    $written = json_decode(file_get_contents($path), true);
    expect($written)
        ->toHaveKey('experimental.modelContextProtocolServer')
        ->and($written['experimental']['modelContextProtocolServer']['transport']['type'])
        ->toBe('stdio');
    // Also keeps the standard map so newer Continue versions still work
    expect($written['mcpServers']['telescope-sarto'])->not->toBeEmpty();
});

it('mergeIntoConfig refuses to overwrite a non-object JSON file', function () {
    $cmd  = new McpInstallCommand();
    $path = $this->tmp . '/broken.json';
    file_put_contents($path, '"a string, not an object"');

    expect(fn () => $cmd->mergeIntoConfig($path, 'cursor', $cmd->snippet('/app')))
        ->toThrow(RuntimeException::class, 'is not a JSON object');
});

it('--print mode emits a JSON snippet without writing files', function () {
    $exit = Illuminate\Support\Facades\Artisan::call(
        'telescope-sarto:mcp-install',
        ['--print' => true, '--cwd' => '/proj']
    );
    expect($exit)->toBe(0);

    $output = Illuminate\Support\Facades\Artisan::output();
    $json   = json_decode(trim($output), true);

    expect($json)->toHaveKey('mcpServers');
    expect($json['mcpServers']['telescope-sarto']['cwd'])->toBe('/proj');
});
