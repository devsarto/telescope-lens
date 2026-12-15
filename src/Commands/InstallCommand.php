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
                            {--quick : No questions: config, Telescope UI, migrations; no AI, no MCP (for CI/CD)}';

    protected $description = 'Install Telescope Lens — publish config, run migrations, configure AI providers, and wire MCP into your AI coding CLI.';

    public function handle(): int
    {
        $started = microtime(true);

        $this->newLine();
        $this->line('<fg=cyan;options=bold>🧠  Telescope Lens — Install Wizard</>');
        $this->line('<fg=gray>━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━</>');

        $this->preflight();

        $quick     = $this->option('quick');
        $totalSteps = 5;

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

        // ── Step 4: AI features (optional) ──────────────────────────────────
        // Issues, alerts and keyword search need no AI. Nothing here is chosen for you:
        // AI is set up only when you say so, and can be added any time later.
        $this->newLine();
        $this->sectionHeader('AI Features (optional)', 4, $totalSteps);
        $this->line('  <fg=gray>Issues, alerts and keyword search work without any AI provider.</>');
        $this->line('  <fg=gray>AI adds natural-language search and one-click root cause, through a provider you choose.</>');
        $this->newLine();

        $vectorStore = 'not used';
        $configured  = $this->envHasAny(['TELESCOPE_AI_EMBEDDING_PROVIDER', 'TELESCOPE_AI_LLM_DRIVER', 'TELESCOPE_AI_PROVIDER']);

        if ($configured) {
            $this->components->twoColumnDetail('AI providers', '<fg=green>kept — embedding: ' . config('telescope-lens.embedding.provider')
                . ', LLM: ' . config('telescope-lens.llm.driver') . '</>');
            $this->line('  <fg=gray>Change them with php artisan telescope-lens:configure</>');
            $vectorStore = $this->embeddingsOn() ? (string) config('telescope-lens.vector_store.driver') : 'not used';
        } elseif (! $quick && confirm('Set up AI features now?', default: false, hint: 'You can do this later with php artisan telescope-lens:configure')) {
            $this->chooseEmbeddingProvider();

            if ($this->chosenEmbeddingProvider !== 'none') {
                $this->newLine();
                $vectorStore = $this->chooseVectorStore();
                if ($vectorStore === 'qdrant') {
                    $this->setupQdrant();
                } else {
                    $this->components->info('pgvector: the migration already created `telescope_vectors`. No extra service needed.');
                }
            }

            $this->newLine();
            $this->chooseLlmDriver();
        } else {
            $this->envWrites['TELESCOPE_AI_EMBEDDING_PROVIDER'] = 'none';
            $this->envWrites['TELESCOPE_AI_LLM_DRIVER']         = 'none';
            $this->components->twoColumnDetail('AI', '<fg=gray>off — add it later with php artisan telescope-lens:configure</>');
        }

        // ── Step 5: AI coding CLI / MCP wiring ──────────────────────────────
        $this->newLine();
        $this->sectionHeader('AI Coding CLI (MCP)', 5, $totalSteps);
        $this->line('  <fg=gray>Expose Telescope Lens as a tool in Claude Desktop / Claude Code / Cursor / Continue / opencode.</>');
        $this->line('  <fg=gray>You can then run: <fg=cyan>@telescope-lens give me failed jobs for user 1</></>');
        $this->newLine();

        if ($quick) {
            $this->components->info('--quick: skipping MCP wiring. Run `php artisan telescope-lens:mcp-install` later.');
        } elseif (confirm('Wire the MCP server into your AI coding CLI now?', default: false,
            hint: 'Edits your AI CLI\'s own settings file. Later: php artisan telescope-lens:mcp-install')) {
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
            $this->components->warn('Queue driver is `sync`: alerts (and AI indexing, if you turn it on) run inside the request. Use redis or database in production.');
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
        $this->components->twoColumnDetail('AI search',    $this->embeddingsOn()
            ? '<fg=green>' . config('telescope-lens.embedding.provider') . " embeddings, {$vectorStore}</>"
            : '<fg=gray>off — keyword search</>');
        $this->components->twoColumnDetail('AI root cause', \DevSarto\TelescopeLens\Support\LlmAvailability::configured()
            ? '<fg=green>' . config('telescope-lens.llm.driver') . '</>'
            : '<fg=gray>off</>');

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
        $this->components->bulletList(array_values(array_filter([
            $this->embeddingsOn() ? 'php artisan telescope-lens:sync-entries   — backfill existing entries into the vector store' : null,
            'php artisan telescope-lens:status         — health check (DB, alerts, AI providers)',
            'php artisan telescope-lens:configure      — add or change AI providers',
            'php artisan telescope-lens:mcp-install    — let Claude Code, Cursor and others read your errors',
        ])));
        $this->newLine();
    }

    /** Will entries be embedded, given what is configured or about to be written? */
    protected function embeddingsOn(): bool
    {
        $provider = (string) ($this->envWrites['TELESCOPE_AI_EMBEDDING_PROVIDER'] ?? config('telescope-lens.embedding.provider', 'none'));

        return ! in_array($provider, ['', 'none', 'off', 'disabled', 'null'], true);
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
