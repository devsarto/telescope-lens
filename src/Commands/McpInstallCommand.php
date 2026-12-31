<?php

namespace DevSarto\TelescopeLens\Commands;

use Illuminate\Console\Command;

/**
 * Wires the telescope-lens MCP server into popular AI coding CLIs / IDEs.
 *
 * Each target's config file is a JSON document with an `mcpServers` (or equivalent)
 * map. We *merge* — never overwrite — preserving any other servers the user has wired up,
 * and we always write a timestamped backup before touching the file.
 *
 * Detection works in two ways:
 *   1. Config file exists at the expected path (existing users).
 *   2. The client binary is installed (new users who haven't opened the tool yet).
 *
 * The same JSON snippet is also printed to stdout for users on tools we don't
 * auto-detect or that use non-JSON config formats.
 */
class McpInstallCommand extends Command
{
    protected $signature = 'telescope-lens:mcp-install
                            {--client=* : One or more clients to wire (claude-desktop, claude-code, cursor, continue, opencode, codex, copilot, copilot-cli). Omit to auto-detect.}
                            {--print : Only print the JSON snippet, do not modify any files}
                            {--cwd= : Override the cwd written into the snippet (defaults to base_path())}';

    protected $description = 'Wire the Telescope Lens MCP server into your AI coding CLI (Claude Desktop, Claude Code, Cursor, Continue, opencode, OpenAI Codex, GitHub Copilot/VS Code, GitHub Copilot CLI).';

    /**
     * Map of supported clients → resolver returning the absolute config-file path
     * (or null when the OS/HOME does not expose a default location).
     *
     * @var array<string, callable():?string>
     */
    private array $targets;

    /**
     * Binaries that, if present on PATH, indicate the client is installed.
     * Used to detect clients that haven't generated a config file yet.
     *
     * @var array<string, string>
     */
    private array $binaries = [
        'claude-code'    => 'claude',
        'cursor'         => 'cursor',
        'opencode'       => 'opencode',
        'codex'          => 'codex',
        'copilot'        => 'code',
        // copilot-cli: detected via ~/.copilot/config.json presence (no standalone binary name)
    ];

    public function __construct()
    {
        parent::__construct();

        $home = $this->homeDir();

        $this->targets = [
            'claude-desktop' => fn () => $this->claudeDesktopPath($home),
            'claude-code'    => fn () => $home ? $home . '/.claude.json' : null,
            'cursor'         => fn () => $home ? $home . '/.cursor/mcp.json' : null,
            'continue'       => fn () => $home ? $home . '/.continue/config.json' : null,
            // opencode (https://opencode.ai) stores MCP servers in config.json under the "mcp" key
            'opencode'       => fn () => $home ? $home . '/.config/opencode/config.json' : null,
            // OpenAI Codex CLI — https://github.com/openai/codex
            // Uses TOML (config.toml), NOT config.json — mergeIntoConfig detects .toml extension.
            // Runs natively in Linux/WSL — no wsl.exe; uses absolute artisan path.
            'codex'          => fn () => $home ? $home . '/.codex/config.toml' : null,
            // GitHub Copilot / VS Code:
            //   In WSL2 VS Code runs on Windows — workspace .vscode/mcp.json is the only path
            //   Windows VS Code actually reads. Global ~/.config/Code/User/mcp.json is Linux-side only.
            //   Outside WSL the global user mcp.json is used as normal.
            'copilot'        => fn () => $this->vscodeMcpPath($home),
            // GitHub Copilot CLI (terminal agent) — ~/.copilot/mcp-config.json, mcpServers format.
            // Runs natively in Linux/WSL — no wsl.exe needed; uses absolute artisan path.
            // Detected by presence of ~/.copilot/config.json (written on first launch).
            'copilot-cli'    => fn () => $home ? $home . '/.copilot/mcp-config.json' : null,
        ];
    }

    public function handle(): int
    {
        $cwd     = $this->option('cwd') ?: base_path();
        $snippet = $this->snippet($cwd);

        if ($this->option('print')) {
            $this->line(json_encode($snippet, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            return self::SUCCESS;
        }

        $clients = (array) $this->option('client');
        if (empty($clients)) {
            $clients = $this->detectInstalledClients();
            if (empty($clients)) {
                $this->components->info('No supported AI CLI config files detected on this machine. Printing snippet you can paste manually:');
                $this->newLine();
                $this->line(json_encode($snippet, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
                return self::SUCCESS;
            }
            $this->components->info('Auto-detected: ' . implode(', ', $clients));
        }

        $written = 0;
        $skipped = 0;

        foreach ($clients as $client) {
            if (! isset($this->targets[$client])) {
                $this->components->error("Unknown client: {$client}");
                $skipped++;
                continue;
            }

            $path = ($this->targets[$client])();
            if (! $path) {
                $this->components->warn("Cannot resolve config path for {$client} (no HOME directory). Skipping.");
                $skipped++;
                continue;
            }

            try {
                $action = $this->mergeIntoConfig($path, $client, $snippet);
                $this->components->twoColumnDetail(
                    "<fg=cyan>{$client}</>",
                    "<fg=green>{$action}</> <fg=gray>{$path}</>"
                );
                $written++;
            } catch (\Throwable $e) {
                $this->components->error("{$client}: " . rtrim($e->getMessage(), '.'));
                $skipped++;
            }
        }

        $this->newLine();
        if ($written === 0) {
            $this->components->error("MCP server not wired: no settings file was changed ({$skipped} skipped).");

            return self::FAILURE;
        }
        $this->components->info("MCP wiring complete. Written: {$written}, skipped: {$skipped}.");
        $this->newLine();
        $this->line('  <fg=green>✓</> Your AI CLI will start the MCP server automatically — no manual startup needed.');
        $this->line('  Health check: <fg=cyan>php artisan telescope-lens:mcp-server --health-check</>');
        $this->line('  Test from your CLI: <fg=cyan>@telescope-lens list_entry_types</>');

        return self::SUCCESS;
    }

    /**
     * The MCP server snippet that every client understands.
     *
     * In WSL2, VS Code runs on the Windows host and cannot exec Linux binaries directly.
     * The command must be `wsl.exe` with the PHP binary and absolute artisan path as args
     * — matching the same pattern used by other WSL-based MCP servers (e.g. laravel-boost).
     */
    public function snippet(string $cwd): array
    {
        $artisan = rtrim($cwd, '/') . '/artisan';

        if ($this->isWsl()) {
            return [
                'mcpServers' => [
                    'telescope-lens' => [
                        'command' => 'wsl.exe',
                        'args'    => [PHP_BINARY ?: 'php', $artisan, 'telescope-lens:mcp-server'],
                    ],
                ],
            ];
        }

        return [
            'mcpServers' => [
                'telescope-lens' => [
                    'command' => PHP_BINARY ?: 'php',
                    // Absolute: some clients (Claude Code, Claude Desktop) start the server in
                    // their own folder and ignore `cwd`.
                    'args'    => [$artisan, 'telescope-lens:mcp-server'],
                    'cwd'     => $cwd,
                ],
            ],
        ];
    }

    /**
     * Returns true when the process is running inside WSL2 (Windows Subsystem for Linux).
     * VS Code runs on the Windows host in this environment, not inside the Linux VM.
     *
     * Can be overridden in tests by setting $this->wslOverride.
     */
    private ?bool $wslOverride = null;

    public function forceWsl(bool $value): void
    {
        $this->wslOverride = $value;
    }

    private function isWsl(): bool
    {
        if ($this->wslOverride !== null) {
            return $this->wslOverride;
        }
        $kernel = @file_get_contents('/proc/version') ?: '';
        return str_contains(strtolower($kernel), 'microsoft');
    }

    /**
     * Detect which targets have an existing config file OR an installed binary.
     *
     * @return list<string>
     */
    private function detectInstalledClients(): array
    {
        $found = [];
        foreach ($this->targets as $client => $resolver) {
            $path = $resolver();
            if ($path && file_exists($path)) {
                $found[] = $client;
                continue;
            }
            // copilot-cli: detect by ~/.copilot/config.json (written on first launch, not a PATH binary)
            if ($client === 'copilot-cli') {
                $home = $this->homeDir();
                if ($home && file_exists($home . '/.copilot/config.json')) {
                    $found[] = $client;
                }
                continue;
            }
            // Also detect by binary presence — catches fresh installs where the
            // user has the tool but hasn't opened it yet (no config file).
            if (isset($this->binaries[$client]) && $this->isBinaryInstalled($this->binaries[$client])) {
                $found[] = $client;
            }
        }
        return $found;
    }

    /**
     * Check whether a binary is available on the system PATH.
     */
    private function isBinaryInstalled(string $binary): bool
    {
        $cmd = PHP_OS_FAMILY === 'Windows' ? 'where' : 'command -v';
        // Suppress all output; we only care about the exit code.
        exec("{$cmd} " . escapeshellarg($binary) . ' 2>/dev/null', $out, $code);
        return $code === 0;
    }

    /**
     * Merge the snippet into $path. Returns a human verb describing the action.
     * Creates parent directories and a timestamped backup when the file already exists.
     * Detects .toml extension and delegates to TOML merge for clients like Codex.
     */
    public function mergeIntoConfig(string $path, string $client, array $snippet): string
    {
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new \RuntimeException("Cannot create directory {$dir}");
        }

        if (str_ends_with($path, '.toml')) {
            return $this->mergeIntoToml($path, $snippet);
        }

        $exists = file_exists($path);
        $config = $exists ? $this->readJsonObject($path) : new \stdClass();

        $this->mergeForClient($config, $client, $snippet['mcpServers']['telescope-lens']);

        $json = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR) . "\n";

        return $this->replaceFile($path, $json, $exists);
    }

    /**
     * The client's settings, as objects: decoded to arrays, an empty `{}` would be written back
     * as `[]`. A file that cannot be read exactly is never replaced: it may hold comments
     * (which some clients allow) or be half edited, and it holds the user's other servers.
     */
    private function readJsonObject(string $path): \stdClass
    {
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException("Cannot read {$path}");
        }
        if (trim($raw) === '') {
            return new \stdClass();
        }

        $config = json_decode($raw);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \RuntimeException("{$path} is not plain JSON (" . json_last_error_msg() . '; comments and trailing commas are not supported here). '
                . 'It was not changed. Add the server yourself: php artisan telescope-lens:mcp-install --print');
        }
        if (! $config instanceof \stdClass) {
            throw new \RuntimeException("{$path} is not a JSON object. It was not changed.");
        }

        return $config;
    }

    /**
     * Writes the new content after copying the old one to a timestamped backup. These files can
     * hold API keys, so the backup is never readable by more people than the original.
     */
    private function replaceFile(string $path, string $content, bool $exists): string
    {
        if ($exists) {
            $backup = $path . '.bak.' . date('Ymd-His');
            $umask  = umask(0077);
            try {
                if (! @copy($path, $backup)) {
                    throw new \RuntimeException("Failed to back up {$path} to {$backup}");
                }
            } finally {
                umask($umask);
            }
            @chmod($backup, fileperms($path) & 0777);
        }

        if (file_put_contents($path, $content, LOCK_EX) === false) {
            throw new \RuntimeException("Failed to write {$path}");
        }

        return $exists ? 'updated' : 'created';
    }

    /**
     * Each client wraps the server map slightly differently.
     *
     * @param  array{command: string, args: list<string>, cwd?: string}  $server
     */
    private function mergeForClient(\stdClass $config, string $client, array $server): void
    {
        [$php, $artisan] = $this->nativeCommand($server);

        match ($client) {
            // Continue puts MCP servers under experimental.modelContextProtocolServer (single server).
            // Its newer schema also accepts the `mcpServers` map under the root: both are written.
            'continue' => [
                $this->put($config, ['experimental', 'modelContextProtocolServer', 'transport'], ['type' => 'stdio'] + $server),
                $this->put($config, ['mcpServers', 'telescope-lens'], $server),
            ],

            // opencode (https://opencode.ai) uses a top-level "mcp" key.
            // Schema (additionalProperties: false): only type, command, environment, enabled, timeout.
            // Default timeout is 5 s which is too short for Laravel bootstrap; set 30 s.
            // The entry is replaced, not merged, to strip keys older installs wrote (e.g. "args",
            // "env") that fail opencode's strict schema.
            'opencode' => $this->put($config, ['mcp', 'telescope-lens'], [
                'type'    => 'local',
                'enabled' => true,
                'command' => [$php, $artisan, 'telescope-lens:mcp-server'],
                'timeout' => 30000,
            ], replace: true),

            // VS Code / GitHub Copilot — standard mcp.json "servers" format.
            // In WSL2 the command is wsl.exe (no cwd field); outside WSL cwd is used.
            'copilot' => $this->put($config, ['servers', 'telescope-lens'], $server, replace: true),

            // GitHub Copilot CLI (terminal agent) — ~/.copilot/mcp-config.json.
            // Uses standard mcpServers format. Runs natively in Linux/WSL — no wsl.exe.
            'copilot-cli' => $this->put($config, ['mcpServers', 'telescope-lens'], [
                'command' => $php,
                'args'    => [$artisan, 'telescope-lens:mcp-server'],
            ]),

            // All other clients (claude-desktop, claude-code, cursor)
            // use the standard top-level mcpServers map.
            default => $this->put($config, ['mcpServers', 'telescope-lens'], $server),
        };
    }

    /**
     * Sets the values at `$path`, creating the objects on the way. What the user added to the
     * entry (an `env`, say) stays, unless `$replace` is given.
     *
     * @param  list<string>  $path
     * @param  array<string, mixed>  $values
     */
    private function put(\stdClass $config, array $path, array $values, bool $replace = false): void
    {
        $node = $config;
        foreach ($path as $i => $key) {
            $child = $node->{$key} ?? null;
            // `[]` is what earlier versions of this command left of an empty `{}`.
            if ($child === null || $child === []) {
                $child = new \stdClass();
            } elseif (! $child instanceof \stdClass) {
                throw new \RuntimeException('"' . implode('.', array_slice($path, 0, $i + 1)) . '" is not a JSON object. The file was not changed.');
            }
            if ($replace && $i === count($path) - 1) {
                $child = new \stdClass();
            }
            $node->{$key} = $child;
            $node         = $child;
        }

        foreach ($values as $key => $value) {
            $node->{$key} = $value;
        }
    }

    /**
     * The PHP binary and the absolute artisan path, for clients that run natively in Linux / WSL
     * (never wsl.exe).
     *
     * @return array{0: string, 1: string}
     */
    private function nativeCommand(array $server): array
    {
        return $server['command'] === 'wsl.exe'
            ? [$server['args'][0], $server['args'][1]]
            : [$server['command'], realpath($server['args'][0]) ?: $server['args'][0]];
    }

    /**
     * Merge the telescope-lens MCP server into a TOML config file (e.g. ~/.codex/config.toml).
     *
     * Codex CLI uses TOML with sections like:
     *   [mcp_servers.telescope-lens]
     *   command = "/usr/bin/php8.3"
     *   args    = ["/abs/path/artisan", "telescope-lens:mcp-server"]
     *   type    = "stdio"
     *
     * Runs natively in Linux/WSL — no wsl.exe; always absolute artisan path.
     * We do a surgical replacement: strip any existing [mcp_servers.telescope-lens] block,
     * then append the new block. No full TOML parser needed.
     */
    private function mergeIntoToml(string $path, array $snippet): string
    {
        [$phpBin, $artisan] = $this->nativeCommand($snippet['mcpServers']['telescope-lens']);

        $exists   = file_exists($path);
        $existing = $exists ? file_get_contents($path) : '';
        if ($existing === false) {
            throw new \RuntimeException("Cannot read {$path}");
        }

        // Strip any existing [mcp_servers.telescope-lens] block (to the next section heading or EOF).
        // Uses a lookahead so that [ inside values (e.g. TOML arrays) don't end the match early.
        $existing = preg_replace(
            '/\[mcp_servers\.telescope-lens\].*?(?=\n\[|\z)/s',
            '',
            $existing
        ) ?? $existing;
        $existing = rtrim($existing);

        $phpStr    = $this->tomlString($phpBin);
        $artisanStr = $this->tomlString($artisan);

        $block = "\n[mcp_servers.telescope-lens]\n"
            . "command = {$phpStr}\n"
            . "args    = [{$artisanStr}, \"telescope-lens:mcp-server\"]\n"
            . "type    = \"stdio\"\n";

        $toml = ($existing === '' ? '' : $existing . "\n") . $block . "\n";

        return $this->replaceFile($path, $toml, $exists);
    }

    /** Encode a string value as a TOML double-quoted string. */
    private function tomlString(string $value): string
    {
        return '"' . addcslashes($value, '"\\') . '"';
    }

    private function homeDir(): ?string
    {
        $home = getenv('HOME') ?: ($_SERVER['HOME'] ?? null);
        return $home ? rtrim($home, '/') : null;
    }

    private function claudeDesktopPath(?string $home): ?string
    {
        if (! $home) {
            return null;
        }
        // Linux first (most CI), then macOS. Windows users are expected to run via WSL or
        // pass --client claude-desktop and a custom path is not needed because we only
        // *write* to the resolved location here.
        $candidates = [
            $home . '/.config/Claude/claude_desktop_config.json',
            $home . '/Library/Application Support/Claude/claude_desktop_config.json',
        ];
        foreach ($candidates as $p) {
            if (file_exists($p)) {
                return $p;
            }
        }
        // Default to the Linux path for fresh installs.
        return $candidates[0];
    }

    /**
     * Resolve the VS Code MCP config path.
     *
     * **WSL2**: VS Code runs on the Windows host. It reads workspace-level
     * `.vscode/mcp.json` (which is in the Linux filesystem but accessible via
     * the WSL mount). The global `~/.config/Code/User/mcp.json` lives on the
     * Linux side and is NOT read by Windows VS Code.
     * → We prefer `.vscode/mcp.json` in the project root (base_path()).
     *
     * **Non-WSL**: VS Code reads its user-level data directory.
     * Candidate order:
     *   1. Existing files (update in-place).
     *   2. VS Code Insiders checked before stable.
     *   3. Falls back to OS-appropriate stable data-dir default.
     */
    public function vscodeMcpPath(?string $home): ?string
    {
        // In WSL, write to the workspace .vscode/mcp.json — the only file
        // Windows VS Code actually reads for this project.
        if ($this->isWsl()) {
            return base_path('.vscode/mcp.json');
        }

        if (! $home) {
            return null;
        }

        $candidates = [
            // Linux — stable
            $home . '/.config/Code/User/mcp.json',
            // Linux — Insiders
            $home . '/.config/Code - Insiders/User/mcp.json',
            // macOS — stable
            $home . '/Library/Application Support/Code/User/mcp.json',
            // macOS — Insiders
            $home . '/Library/Application Support/Code - Insiders/User/mcp.json',
        ];

        foreach ($candidates as $p) {
            if (file_exists($p)) {
                return $p;
            }
        }

        // No existing file found — create in the correct OS-specific data directory.
        if (PHP_OS_FAMILY === 'Darwin') {
            return $home . '/Library/Application Support/Code/User/mcp.json';
        }

        return $home . '/.config/Code/User/mcp.json';
    }
}
