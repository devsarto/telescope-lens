<?php

namespace DevSarto\TelescopeLens\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use DevSarto\TelescopeLens\Commands\Concerns\HasAiProviderWizard;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\spin;

class InstallCommand extends Command
{
    use HasAiProviderWizard;

    protected $signature = 'telescope-lens:install
                            {--force : Overwrite existing config/views}
                            {--quick : Skip wizard and use all defaults (for CI/CD)}';

    protected $description = 'Install Telescope Lens — publish config, run migrations, configure AI providers, and wire MCP into your AI coding CLI.';

    public function handle(): int
    {
        $started = microtime(true);

        $this->newLine();
        $this->line('<fg=cyan;options=bold>🧠  Telescope Lens — Install Wizard</>');
        $this->line('<fg=gray>━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━</>');

        $this->preflight();

        $quick     = $this->option('quick');
        $totalSteps = 8;

        // ── Step 1: Publish config ──────────────────────────────────────────
        $this->sectionHeader('Publish Config', 1, $totalSteps);
        $this->components->task('Publishing telescope-lens config', function () {
            $force = $this->option('force');
            if (! $force && file_exists(config_path('telescope-lens.php'))) {
                return; // Already published — skip silently.
            }
            $this->callSilently('vendor:publish', [
                '--tag'   => 'telescope-lens-config',
                '--force' => $force,
            ]);
        });

        // ── Step 2: Telescope UI injection ─────────────────────────────────
        $this->newLine();
        $this->sectionHeader('Telescope UI Integration', 2, $totalSteps);
        $injectUi = $quick || confirm('Inject AI search into the default Telescope UI?', default: true);
        if ($injectUi) {
            $this->components->task('Publishing Telescope layout override', function () {
                // Always force: the layout is package-owned — users should always
                // get the latest version. Running install again is the safe upgrade path.
                $this->callSilently('vendor:publish', [
                    '--tag'   => 'telescope-lens-telescope-views',
                    '--force' => true,
                ]);
            });
        }

        // ── Step 3: Database migration ──────────────────────────────────────
        $this->newLine();
        $this->sectionHeader('Database Migration', 3, $totalSteps);
        $runMigrations = $quick || confirm('Run database migrations?', default: true);
        if ($runMigrations) {
            // Belt-and-braces: also publish so users who prefer copies in their own
            // database/migrations folder get them. Provider already loadMigrationsFrom()s
            // the package directory, so `migrate` runs even without publishing.
            $this->components->task('Publishing migrations (optional copies)', function () {
                $this->callSilently('vendor:publish', [
                    '--tag'   => 'telescope-lens-migrations',
                    '--force' => $this->option('force'),
                ]);
            });
            $this->components->task('Running migrations', function () {
                return $this->call('migrate', ['--force' => true]) === 0;
            });

            // Self-heal: if the user upgraded telescope-lens from a version where
            // 000002 was a no-op on non-pgvector drivers, the migrations table
            // already records that migration as run — so `migrate` skips our new
            // logic and the checkpoint table never gets created. Detect + fix.
            $this->components->task('Verifying telescope_vectors checkpoint table', function () {
                return $this->ensureVectorCheckpointTable();
            });
        }

        // ── Step 4: Vector store ────────────────────────────────────────────
        $this->newLine();
        $this->sectionHeader('Vector Store', 4, $totalSteps);
        if ($quick) {
            // pgvector only makes sense on PostgreSQL; elsewhere leave the setting alone
            // (nothing is embedded in a --quick install anyway).
            $driver = null;
            try {
                $driver = DB::connection(config('telescope.storage.database.connection'))->getDriverName();
            } catch (\Throwable) {
            }

            if ($driver === 'pgsql') {
                $vectorStore                               = 'pgvector';
                $this->envWrites['TELESCOPE_VECTOR_STORE'] = 'pgvector';
                $this->components->twoColumnDetail('Vector store', '<fg=green>pgvector (PostgreSQL detected)</>');
            } else {
                $vectorStore = (string) config('telescope-lens.vector_store.driver', 'qdrant');
                $this->components->twoColumnDetail('Vector store', '<fg=gray>not used without an embedding provider</>');
            }
        } else {
            $vectorStore = $this->chooseVectorStore();
        }

        // ── Step 5: Embedding provider ──────────────────────────────────────
        $this->newLine();
        $this->sectionHeader('Embedding Provider', 5, $totalSteps);
        if ($quick) {
            // --quick is the no-AI install: issues, alerts and keyword search. It never
            // points the app at a provider that may not be running, and it leaves a
            // provider you already configured alone.
            if ($this->envHasAny(['TELESCOPE_AI_EMBEDDING_PROVIDER', 'TELESCOPE_AI_PROVIDER'])) {
                $this->components->twoColumnDetail('Embedding', '<fg=green>kept — ' . config('telescope-lens.embedding.provider') . '</>');
            } else {
                $this->envWrites['TELESCOPE_AI_EMBEDDING_PROVIDER'] = 'none';
                $this->components->twoColumnDetail('Embedding', '<fg=gray>none — keyword search (add AI later with telescope-lens:configure)</>');
            }
        } else {
            $this->chooseEmbeddingProvider();
        }

        // ── Step 6: LLM ─────────────────────────────────────────────────────
        $this->newLine();
        $this->sectionHeader('LLM — Query Understanding', 6, $totalSteps);
        if ($quick) {
            if ($this->envHasAny(['TELESCOPE_AI_LLM_DRIVER', 'TELESCOPE_AI_PROVIDER'])) {
                $this->components->twoColumnDetail('LLM', '<fg=green>kept — ' . config('telescope-lens.llm.driver') . '</>');
            } else {
                $this->envWrites['TELESCOPE_AI_LLM_DRIVER'] = 'none';
                $this->components->twoColumnDetail('LLM', '<fg=gray>none — AI explain / root cause off (add later with telescope-lens:configure)</>');
            }
        } else {
            $this->chooseLlmDriver();
        }

        // ── Step 7: Vector store-specific setup ─────────────────────────────
        $this->newLine();
        $this->sectionHeader('Vector Store Setup', 7, $totalSteps);
        if ($vectorStore === 'qdrant' && ! $quick) {
            $this->setupQdrant();
        } elseif ($vectorStore === 'pgvector') {
            $this->components->info('pgvector: the migration already created `telescope_vectors`. No extra service needed.');
        } else {
            $this->components->info('Skipped in --quick mode. Run `telescope-lens:status` to verify connectivity.');
        }

        // ── Step 8: AI coding CLI / MCP wiring ──────────────────────────────
        $this->newLine();
        $this->sectionHeader('AI Coding CLI (MCP)', 8, $totalSteps);
        $this->line('  <fg=gray>Expose Telescope Lens as a tool in Claude Desktop / Claude Code / Cursor / Continue / opencode.</>');
        $this->line('  <fg=gray>You can then run: <fg=cyan>@telescope-lens give me failed jobs for user 1</></>');
        $this->newLine();

        if ($quick) {
            $this->components->info('--quick: skipping MCP wiring. Run `php artisan telescope-lens:mcp-install` later.');
        } elseif (confirm('Wire the MCP server into your AI coding CLI now?', default: true)) {
            $this->call('telescope-lens:mcp-install');
        }

        // ── Write .env ───────────────────────────────────────────────────────
        $this->newLine();
        $this->line('<fg=gray>━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━</>');
        $this->writeEnv();

        // ── Summary card ─────────────────────────────────────────────────────
        $this->summaryCard($started, $vectorStore);

        return Command::SUCCESS;
    }

    /**
     * Pre-flight: surface the runtime environment up-front so the user knows
     * exactly what we're installing into before answering any prompts.
     */
    protected function preflight(): void
    {
        $this->newLine();
        $this->line('<fg=cyan;options=bold>━━ Pre-flight ━━</>');
        $this->newLine();

        $phpVersion       = PHP_VERSION;
        $laravelVersion   = $this->laravel->version();
        $telescopePresent = class_exists(\Laravel\Telescope\Telescope::class) ? '<fg=green>yes</>' : '<fg=red>NOT INSTALLED</>';
        $queueDriver      = config('queue.default', 'sync');

        try {
            $dbDriver = DB::connection(config('telescope.storage.database.connection'))->getDriverName();
        } catch (\Throwable) {
            $dbDriver = '<fg=yellow>unknown</>';
        }

        $this->components->twoColumnDetail('PHP',         "<fg=gray>{$phpVersion}</>");
        $this->components->twoColumnDetail('Laravel',     "<fg=gray>{$laravelVersion}</>");
        $this->components->twoColumnDetail('Telescope',   $telescopePresent);
        $this->components->twoColumnDetail('Telescope DB driver', "<fg=gray>{$dbDriver}</>");
        $this->components->twoColumnDetail('Queue driver',"<fg=gray>{$queueDriver}</>");

        if ($queueDriver === 'sync') {
            $this->newLine();
            $this->components->warn('Queue driver is `sync`. Real-time vector indexing will run inline on every Telescope write — switch to redis/database for production.');
        }

        $this->newLine();
    }

    /**
     * Final summary card with elapsed time, env diff, useful commands, and the UI URL.
     */
    protected function summaryCard(float $startedAt, string $vectorStore): void
    {
        $elapsed = number_format(microtime(true) - $startedAt, 1);

        $this->newLine();
        $this->line('<fg=green;options=bold>✓  Telescope Lens installed in ' . $elapsed . 's</>');
        $this->line('<fg=gray>━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━</>');

        $lensPath = ltrim(config('telescope-lens.route.prefix', 'telescope-lens'), '/');

        $this->components->twoColumnDetail('UI',           '<fg=blue>' . url($lensPath) . '</>');
        $this->components->twoColumnDetail('Vector store', "<fg=green>{$vectorStore}</>");
        $this->components->twoColumnDetail('MCP',          '<fg=green>started automatically by your AI CLI</>');
        $this->components->twoColumnDetail('MCP health',   '<fg=gray>php artisan telescope-lens:mcp-server --health-check</>');

        $channels = app(\DevSarto\TelescopeLens\Services\Alerts\AlertDispatcher::class)->channels();
        $this->components->twoColumnDetail('Issues', '<fg=green>recording — every exception Telescope stores is grouped</>');
        $this->components->twoColumnDetail(
            'Alerts',
            $channels ? '<fg=green>' . implode(', ', $channels) . '</>' : '<fg=yellow>no channel yet</>'
        );

        $this->newLine();
        $this->line('<fg=yellow>Next steps:</>');
        $this->components->bulletList(array_merge($channels ? [] : [
            'Add TELESCOPE_LENS_ALERT_MAIL_TO and / or TELESCOPE_LENS_ALERT_SLACK_WEBHOOK to .env, then:',
        ], [
            'php artisan telescope-lens:alerts:test    — send a sample alert to each configured channel',
            'php artisan telescope-lens:issues:backfill — group the exceptions Telescope already holds',
        ]));
        $this->components->bulletList([
            'php artisan telescope-lens:sync-entries   — backfill existing entries into the vector store',
            'php artisan telescope-lens:status         — health check (DB, vector store, embedding, LLM)',
            'php artisan telescope-lens:mcp-install    — re-wire MCP into another AI CLI later',
            'php artisan telescope-lens:configure      — reconfigure AI providers',
        ]);
        $this->newLine();
    }

    /** Is any of these keys already set (non-empty) in the application's .env? */
    protected function envHasAny(array $keys): bool
    {
        $envPath = base_path('.env');
        $content = is_file($envPath) ? (string) file_get_contents($envPath) : '';

        foreach ($keys as $key) {
            if (preg_match('/^' . preg_quote($key, '/') . '=\s*\S+/m', $content)) {
                return true;
            }
        }

        return false;
    }
}
