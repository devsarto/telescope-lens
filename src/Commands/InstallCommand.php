<?php

namespace DevSarto\TelescopeLens\Commands;

use DevSarto\TelescopeLens\Support\PublishedConfig;
use DevSarto\TelescopeLens\Services\TelemetryStorage;
use Illuminate\Console\Command;
use Laravel\Telescope\Contracts\EntriesRepository;
use Illuminate\Support\Facades\DB;
use DevSarto\TelescopeLens\Commands\Concerns\HasAiProviderWizard;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\select;

class InstallCommand extends Command
{
    use HasAiProviderWizard;

    protected $signature = 'telescope-lens:install
                            {--force : Overwrite existing config/views}
                            {--storage= : existing, lens_sqlite or a named Laravel connection}
                            {--prepare-only : Initialize a separate empty destination without switching the application}
                            {--inject-ui : Publish the optional Telescope layout}
                            {--quick : Non-interactive setup without UI changes, AI or MCP}';

    protected $description = 'Install Telescope Lens — publish config, run migrations, configure AI providers, and wire MCP into your AI coding CLI.';

    public function handle(TelemetryStorage $storage): int
    {
        $started = microtime(true);

        $this->newLine();
        $this->line('<fg=cyan;options=bold>🧠  Telescope Lens — Install Wizard</>');
        $this->line('<fg=gray>━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━</>');

        if (! $this->laravel->bound(EntriesRepository::class) || config('telescope.driver') !== 'database') {
            $this->error('Enable Telescope package discovery and its database driver before installing Lens.');
            return self::FAILURE;
        }

        $this->preflight();
        $previous = $storage->current();
        try {
            $target = $this->chooseStorage($storage);
            if ($this->option('prepare-only')) {
                return $this->prepareDestination($storage, $target);
            }
            if ($target !== $previous) {
                if ($storage->sharesPrimary($target)) {
                    throw new \RuntimeException('The destination points at the application database.');
                }
                if ($this->laravel->configurationIsCached() || ! is_writable(base_path('.env')) || config('telescope-lens.storage_connection')) {
                    throw new \RuntimeException('Set TELESCOPE_DB_CONNECTION in the deployment environment and rebuild configuration first.');
                }
                if ($storage->nativeTables($previous) !== []) {
                    throw new \RuntimeException('Existing Telescope data detected. Use --prepare-only and follow the storage cutover guide.');
                }
            }
            $storage->provision($target);
            $tables = $storage->nativeTables($target);
            if ($tables && count($tables) !== count(TelemetryStorage::CORE)) {
                throw new \RuntimeException('Incomplete Telescope schema. Repair the native migration before continuing.');
            }
            // A failed migration must not leave published migrations pointing at the primary DB.
            if ($target !== $previous) {
                $this->envWrites['TELESCOPE_DB_CONNECTION'] = $target;
                $this->writeEnv();
                unset($this->envWrites['TELESCOPE_DB_CONNECTION']);
                $env = \Dotenv\Dotenv::parse(file_get_contents(base_path('.env')));
                if (($env['TELESCOPE_DB_CONNECTION'] ?? null) !== $target) {
                    throw new \RuntimeException('Could not persist TELESCOPE_DB_CONNECTION. Check your deployment configuration.');
                }
            }
            $this->line("  Telemetry connection: {$target}");
            if ($storage->sharesPrimary($target)) {
                $this->warn('Telemetry shares the application database.');
            }
        } catch (\Throwable $e) {
            $this->error($e::class === \RuntimeException::class
                ? $e->getMessage() : 'Cannot initialize telemetry storage. Check connectivity and permissions.');
            return self::FAILURE;
        } finally {
            if ($this->option('prepare-only')) {
                TelemetryStorage::configure($previous);
            }
        }

        $quick     = $this->option('quick');
        $totalSteps = 5;

        // ── Step 1: Publish config ──────────────────────────────────────────
        $this->sectionHeader('Publish Config', 1, $totalSteps);
        $this->components->task('Publishing telescope-lens config', function () {
            $force = $this->option('force');
            if (! $force && file_exists(config_path('telescope-lens.php'))) {
                return; // Already published: kept as it is.
            }
            $this->callSilently('vendor:publish', [
                '--tag'   => 'telescope-lens-config',
                '--force' => $force,
            ]);
        });

        if (PublishedConfig::isOutdated()) {
            $this->components->warn('Your config/telescope-lens.php is from before 1.2. It reads only TELESCOPE_AI_* names and can turn AI on '
                . 'from OPENAI_API_KEY or HF_TOKEN. Update it: ' . PublishedConfig::UPDATE_HINT . '.');
        }

        // ── Step 2: Telescope UI injection ─────────────────────────────────
        $this->newLine();
        $this->sectionHeader('Telescope UI Integration', 2, $totalSteps);
        $injectUi = $this->option('inject-ui') || (! $quick && confirm('Inject AI search into the default Telescope UI?', default: false));
        if ($injectUi) {
            $this->components->task('Publishing Telescope layout override', function () {
                $this->callSilently('vendor:publish', [
                    '--tag'   => 'telescope-lens-telescope-views',
                    '--force' => $this->option('force'),
                ]);
            });
        }

        // ── Step 3: Database migration ──────────────────────────────────────
        $this->newLine();
        $this->sectionHeader('Database Migration', 3, $totalSteps);
        $runMigrations = $quick || confirm('Run database migrations?', default: true);
        if ($runMigrations) {
            try {
                $paths = [dirname(__DIR__, 2).'/database/migrations'];
                if (! $tables) {
                    $native = glob(database_path('migrations/*_create_telescope_entries_table.php')) ?: [];
                    if (! $native && ! is_file(app_path('Providers/TelescopeServiceProvider.php'))) {
                        if ($this->call('telescope:install') !== self::SUCCESS) {
                            return self::FAILURE;
                        }
                    } elseif (! $native) {
                        $this->call('vendor:publish', ['--tag' => 'telescope-migrations']);
                    }
                    $native = glob(database_path('migrations/*_create_telescope_entries_table.php')) ?: [];
                    if (count($native) !== 1) {
                        $this->error('Expected one native Telescope migration. Check telescope:install.');
                        return self::FAILURE;
                    }
                    $paths[] = $native[0];
                }

                $this->migrateStorage($paths);
                if (! $this->ensureVectorCheckpointTable()) {
                    return self::FAILURE;
                }
                $problems = $storage->problems();
                foreach ($problems as $problem) {
                    $this->warn($problem);
                }
                if ($problems) {
                    return self::FAILURE;
                }
            } catch (\Throwable $e) {
                $this->error('Telemetry setup failed ('.get_class($e).'). Check migration history, database access and telescope-lens:status.');
                return self::FAILURE;
            }
        } else {
            $this->warn('Migrations skipped. Run telescope:install if needed, then migrate and check telescope-lens:status.');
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
        $configured  = $this->envHasAny(['TELESCOPE_LENS_EMBEDDING_PROVIDER', 'TELESCOPE_LENS_LLM_DRIVER', 'TELESCOPE_LENS_PROVIDER', 'TELESCOPE_AI_EMBEDDING_PROVIDER', 'TELESCOPE_AI_LLM_DRIVER', 'TELESCOPE_AI_PROVIDER']);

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
            $this->envWrites['TELESCOPE_LENS_EMBEDDING_PROVIDER'] = 'none';
            $this->envWrites['TELESCOPE_LENS_LLM_DRIVER']         = 'none';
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

    private function chooseStorage(TelemetryStorage $storage): string
    {
        $selected = $this->option('storage');
        $current = $storage->current();
        if ($selected !== null) {
            return $selected === 'existing' ? $current : $selected;
        }
        if ($this->option('prepare-only')) {
            throw new \RuntimeException('Specify the destination with --storage.');
        }
        if (config('telescope-lens.storage_connection') || $current !== config('database.default')
            || $storage->nativeTables($current)) {
            return $current;
        }
        if ($this->option('quick') || ! $this->input->isInteractive()) {
            if (! app()->environment('local', 'testing')) {
                throw new \RuntimeException('Choose --storage=<connection> for production or explicitly select --storage=existing.');
            }
            return TelemetryStorage::SQLITE;
        }

        $options = [TelemetryStorage::SQLITE => 'Dedicated SQLite file (single host)'];
        foreach (array_keys(config('database.connections')) as $name) {
            if ($name !== $current && $name !== TelemetryStorage::SQLITE) {
                $options[$name] = "Named connection: {$name}";
            }
        }
        $options[$current] = "Share application connection: {$current}";

        return select('Where should Telescope and Lens store telemetry?', $options,
            hint: 'Use a dedicated PostgreSQL or MySQL connection for production.');
    }

    private function prepareDestination(TelemetryStorage $storage, string $target): int
    {
        if ($target === $storage->current() || $storage->sharesPrimary($target)) {
            throw new \RuntimeException('Preparation requires a separate destination connection.');
        }
        $storage->provision($target);
        if ($storage->nativeTables($target) || DB::connection($target)->getSchemaBuilder()->hasTable('telescope_lens_issues')) {
            throw new \RuntimeException('Destination already contains telemetry. No changes made.');
        }
        $native = dirname((new \ReflectionClass(\Laravel\Telescope\Telescope::class))->getFileName(), 2).'/database/migrations';
        $vectors = config('telescope-lens.pgvector.connection');
        try {
            config(['telescope-lens.pgvector.connection' => null]);
            $this->migrateStorage([$native, dirname(__DIR__, 2).'/database/migrations'], $target);
            if ($problems = $storage->problems()) {
                throw new \RuntimeException(implode(' ', $problems));
            }
        } finally {
            config(['telescope-lens.pgvector.connection' => $vectors]);
        }
        $this->info("Prepared {$target}. No data copied. The application's storage selection is unchanged.");

        return self::SUCCESS;
    }

    private function migrateStorage(array $paths, ?string $destination = null): void
    {
        // Running the host's other pending migrations is outside this installer's scope.
        $migrator = app('migrator');
        $migrator->usingConnection($destination, function () use ($migrator, $paths) {
            if (! $migrator->repositoryExists()) {
                $migrator->getRepository()->createRepository();
            }
            $migrator->run($paths);
        });
        \DevSarto\TelescopeLens\TelescopeLensServiceProvider::ensureSearchTextColumn();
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
        $this->components->twoColumnDetail('Issues', $this->laravel['config']->get('telescope-lens.issues.enabled') ? 'enabled' : 'disabled');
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
        $provider = (string) ($this->envWrites['TELESCOPE_LENS_EMBEDDING_PROVIDER'] ?? config('telescope-lens.embedding.provider', 'none'));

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
