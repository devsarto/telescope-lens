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
                $this->components->error("{$client}: {$e->getMessage()}");
                $skipped++;
            }
        }

        $this->newLine();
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
        if ($this->isWsl()) {
            $artisan = rtrim($cwd, '/') . '/artisan';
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
                    'args'    => ['artisan', 'telescope-lens:mcp-server'],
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
            return $this->mergeIntoToml($path, $client, $snippet);
        }

        $existing = [];
        $action   = 'created';

        if (file_exists($path)) {
            $raw      = file_get_contents($path) ?: '';
            $existing = $raw === '' ? [] : (json_decode($raw, true) ?: []);
            if (! is_array($existing)) {
                throw new \RuntimeException("{$path} is not a JSON object");
            }

            $backup = $path . '.bak.' . date('Ymd-His');
            if (! @copy($path, $backup)) {
                throw new \RuntimeException("Failed to back up {$path} to {$backup}");
            }
            $action = 'updated';
        }

        $merged = $this->mergeForClient($existing, $client, $snippet['mcpServers']);

        $json = json_encode($merged, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        if (file_put_contents($path, $json, LOCK_EX) === false) {
            throw new \RuntimeException("Failed to write {$path}");
        }

        return $action;
    }

    /**
     * Each client wraps the server map slightly differently.
     */
    private function mergeForClient(array $existing, string $client, array $servers): array
    {
        $server = $servers['telescope-lens'];

        return match ($client) {
            // Continue puts MCP servers under experimental.modelContextProtocolServer (single server).
            // For multi-server users, fall back to the same `mcpServers` map under the root,
            // which Continue's newer schema also accepts.
            'continue' => array_replace_recursive($existing, [
                'experimental' => [
                    'modelContextProtocolServer' => [
                        'transport' => array_filter([
                            'type'    => 'stdio',
                            'command' => $server['command'],
                            'args'    => $server['args'],
                            'cwd'     => $server['cwd'] ?? null,
                        ], fn ($v) => $v !== null),
                    ],
                ],
                'mcpServers' => $servers,
            ]),

            // opencode (https://opencode.ai) uses a top-level "mcp" key.
            // Schema (additionalProperties: false): only type, command, environment, enabled, timeout.
            // No cwd support — always use absolute artisan path so the server boots correctly.
            // In WSL the snippet already has an absolute artisan path in args[1].
            // Outside WSL we reconstruct it from cwd.
            // Default timeout is 5 s which is too short for Laravel bootstrap; set 30 s.
            // We completely replace the telescope-lens entry (not deep-merge) to strip stale keys
            // from older installs (e.g. "args", "env") that fail opencode's strict schema.
            'opencode' => array_merge($existing, [
                'mcp' => array_merge($existing['mcp'] ?? [], [
                    'telescope-lens' => [
                        'type'    => 'local',
                        'enabled' => true,
                        'command' => $server['command'] === 'wsl.exe'
                            // WSL snippet: args already contain [php, /abs/artisan, command]
                            ? $server['args']
                            // Non-WSL: build [php, /abs/artisan, command] from cwd
                            : [
                                $server['command'],
                                realpath(($server['cwd'] ?? '') . '/artisan') ?: (($server['cwd'] ?? '') . '/artisan'),
                                'telescope-lens:mcp-server',
                            ],
                        'timeout' => 30000,
                    ],
                ]),
            ]),

            // VS Code / GitHub Copilot — standard mcp.json "servers" format.
            // In WSL2 the command is wsl.exe (no cwd field); outside WSL cwd is used.
            'copilot' => array_merge($existing, [
                'servers' => array_merge($existing['servers'] ?? [], [
                    'telescope-lens' => $server['command'] === 'wsl.exe'
                        ? ['command' => 'wsl.exe', 'args' => $server['args']]
                        : ['command' => $server['command'], 'args' => $server['args'], 'cwd' => $server['cwd']],
                ]),
            ]),

            // GitHub Copilot CLI (terminal agent) — ~/.copilot/mcp-config.json.
            // Uses standard mcpServers format. Runs natively in Linux/WSL — no wsl.exe.
            // Always use absolute artisan path since the CLI may be invoked from any cwd.
            'copilot-cli' => array_replace_recursive($existing, [
                'mcpServers' => [
                    'telescope-lens' => [
                        'command' => $server['command'] === 'wsl.exe'
                            // Already absolute Linux PHP path in args[0]
                            ? $server['args'][0]
                            : $server['command'],
                        'args' => $server['command'] === 'wsl.exe'
                            // args[1] = /abs/artisan, args[2] = telescope-lens:mcp-server
                            ? [$server['args'][1], $server['args'][2]]
                            : [
                                realpath(($server['cwd'] ?? '') . '/artisan') ?: (($server['cwd'] ?? '') . '/artisan'),
                                'telescope-lens:mcp-server',
                            ],
                    ],
                ],
            ]),

            // All other clients (claude-desktop, claude-code, cursor, copilot-cli)
            // use the standard top-level mcpServers map.
            default => array_replace_recursive($existing, ['mcpServers' => $servers]),
        };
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
    private function mergeIntoToml(string $path, string $client, array $snippet): string
    {
        $server = $snippet['mcpServers']['telescope-lens'];

        // Build absolute PHP path and artisan path (never wsl.exe for native Linux tools)
        $phpBin  = $server['command'] === 'wsl.exe' ? $server['args'][0] : $server['command'];
        $artisan = $server['command'] === 'wsl.exe'
            ? $server['args'][1]
            : (realpath(($server['cwd'] ?? '') . '/artisan') ?: (($server['cwd'] ?? '') . '/artisan'));

        $action   = 'created';
        $existing = '';

        if (file_exists($path)) {
            $existing = file_get_contents($path) ?: '';
            $backup   = $path . '.bak.' . date('Ymd-His');
            if (! @copy($path, $backup)) {
                throw new \RuntimeException("Failed to back up {$path} to {$backup}");
            }
            $action = 'updated';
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

        if (file_put_contents($path, $toml, LOCK_EX) === false) {
            throw new \RuntimeException("Failed to write {$path}");
        }

        return $action;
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
