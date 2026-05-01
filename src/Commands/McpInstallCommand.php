<?php

namespace DevSarto\TelescopeSarto\Commands;

use Illuminate\Console\Command;

/**
 * Wires the telescope-sarto MCP server into popular AI coding CLIs / IDEs.
 *
 * Each target's config file is a JSON document with an `mcpServers` (or equivalent)
 * map. We *merge* — never overwrite — preserving any other servers the user has wired up,
 * and we always write a timestamped backup before touching the file.
 *
 * The same JSON snippet is also printed to stdout for users on tools we don't (yet)
 * auto-detect (Copilot CLI, opencode in custom locations, etc.).
 */
class McpInstallCommand extends Command
{
    protected $signature = 'telescope-sarto:mcp-install
                            {--client=* : One or more clients to wire (claude-desktop, claude-code, cursor, continue, opencode). Omit to auto-detect.}
                            {--print : Only print the JSON snippet, do not modify any files}
                            {--cwd= : Override the cwd written into the snippet (defaults to base_path())}';

    protected $description = 'Wire the Telescope Sarto MCP server into your AI coding CLI (Claude Desktop, Claude Code, Cursor, Continue, opencode).';

    /**
     * Map of supported clients → resolver returning the absolute config-file path
     * (or null when the OS/HOME does not expose a default location).
     *
     * @var array<string, callable():?string>
     */
    private array $targets;

    public function __construct()
    {
        parent::__construct();

        $home = $this->homeDir();

        $this->targets = [
            'claude-desktop' => fn () => $this->claudeDesktopPath($home),
            'claude-code'    => fn () => $home ? $home . '/.claude.json' : null,
            'cursor'         => fn () => $home ? $home . '/.cursor/mcp.json' : null,
            'continue'       => fn () => $home ? $home . '/.continue/config.json' : null,
            'opencode'       => fn () => $home ? $home . '/.config/opencode/mcp.json' : null,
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
        $this->line('  Test from your CLI: <fg=cyan>@telescope-sarto list_entry_types</>');
        $this->line('  Verify server boot: <fg=cyan>php artisan telescope-sarto:mcp-server --health-check</>');

        return self::SUCCESS;
    }

    /**
     * The MCP server snippet that every client understands (Claude/Cursor/Continue/opencode
     * all accept the same {command,args,cwd} shape).
     */
    public function snippet(string $cwd): array
    {
        return [
            'mcpServers' => [
                'telescope-sarto' => [
                    'command' => PHP_BINARY ?: 'php',
                    'args'    => ['artisan', 'telescope-sarto:mcp-server'],
                    'cwd'     => $cwd,
                ],
            ],
        ];
    }

    /**
     * Detect which targets have an existing config file we can merge into.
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
            }
        }
        return $found;
    }

    /**
     * Merge the snippet into $path. Returns a human verb describing the action.
     * Creates parent directories and a timestamped backup when the file already exists.
     */
    public function mergeIntoConfig(string $path, string $client, array $snippet): string
    {
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new \RuntimeException("Cannot create directory {$dir}");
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
        return match ($client) {
            // Continue puts MCP servers under experimental.modelContextProtocolServer (single server).
            // For multi-server users, fall back to the same `mcpServers` map under the root,
            // which Continue's newer schema also accepts.
            'continue' => array_replace_recursive($existing, [
                'experimental' => [
                    'modelContextProtocolServer' => [
                        'transport' => [
                            'type'    => 'stdio',
                            'command' => $servers['telescope-sarto']['command'],
                            'args'    => $servers['telescope-sarto']['args'],
                            'cwd'     => $servers['telescope-sarto']['cwd'],
                        ],
                    ],
                ],
                'mcpServers' => $servers,
            ]),
            // All other clients use the standard top-level mcpServers map.
            default => array_replace_recursive($existing, ['mcpServers' => $servers]),
        };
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
}
