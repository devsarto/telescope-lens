<?php

namespace DevSarto\TelescopeLens\Commands;

use DevSarto\TelescopeLens\Services\Integrations\TicketDeliveries;
use DevSarto\TelescopeLens\Services\TelemetryStorage;
use DevSarto\TelescopeLens\Services\Transport\DeferredTransport;
use DevSarto\TelescopeLens\Services\Transport\HttpTransport;
use DevSarto\TelescopeLens\Services\Transport\Spool;
use DevSarto\TelescopeLens\Services\VectorTable;
use DevSarto\TelescopeLens\Support\EmbeddingAvailability;
use DevSarto\TelescopeLens\Support\EmbeddingModels;
use DevSarto\TelescopeLens\Support\LlmAvailability;
use DevSarto\TelescopeLens\Support\PublishedConfig;
use Illuminate\Console\Command;
use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;

class StatusCommand extends Command
{
    use UsesTelescopeDatabase;

    protected $signature = 'telescope-lens:status {--strict : Fail on incomplete storage or unsafe production settings}';
    protected $description = 'Show Telescope Lens health: config, connections, and entry counts.';

    public function handle(TelemetryStorage $storage, Spool $spool, TicketDeliveries $tickets): int
    {
        $this->newLine();
        $this->line('<fg=cyan;options=bold>🧠  Telescope Lens — Status</>');
        $this->line('<fg=gray>━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━</>');
        $this->newLine();

        // ── Config ─────────────────────────────────────────────────────────
        $this->line('<options=bold>Storage and delivery</>');
        $name = $storage->current();
        $this->components->twoColumnDetail('Application connection', config('database.default'));
        $this->components->twoColumnDetail('Telemetry connection', $name);
        $this->components->twoColumnDetail('Telescope recording', config('telescope.enabled') ? 'enabled' : 'disabled');
        $this->components->twoColumnDetail('Issue delivery', DeferredTransport::enabled()
            ? (DeferredTransport::queued() ? 'queue: '.DeferredTransport::connection() : 'scheduled spool')
            : 'inline');
        $this->components->twoColumnDetail('Emergency spool', $spool->count().' waiting');
        $this->components->twoColumnDetail('Monitor summaries', $spool->forwarded()->count().' waiting');
        try {
            $warnings = $storage->problems();
        } catch (\Throwable) {
            $this->error('Telemetry storage unavailable. Check the named connection and permissions.');
            return self::FAILURE;
        }
        if ($storage->sharesPrimary($name)) {
            $warnings[] = 'Telemetry shares the application database.';
        }
        if (config("database.connections.{$name}.driver") === 'sqlite') {
            $file = config("database.connections.{$name}.database");
            if ($file !== ':memory:' && (! is_writable($file) || ! is_writable(dirname($file)))) {
                $warnings[] = 'SQLite requires a writable database file and parent directory.';
            }
        }
        $vectorConnection = config('telescope-lens.pgvector.connection');
        if ($vectorConnection && $storage->sharesPrimary($vectorConnection)) {
            $warnings[] = 'The vector checkpoint table uses the application database.';
        }
        if (config('telescope-lens.spool.enabled', true)) {
            $directory = $spool->path();
            while (! file_exists($directory) && dirname($directory) !== $directory) {
                $directory = dirname($directory);
            }
            if (! is_dir($directory) || ! is_writable($directory)) {
                $warnings[] = 'The spool directory or its parent is not writable.';
            }
        }
        if (! DeferredTransport::enabled()) {
            $warnings[] = 'Issue processing is inline. Enable TELESCOPE_LENS_ASYNC_EVENTS for production.';
        }
        if (DeferredTransport::enabled() && ! DeferredTransport::queued() &&
            (! config('telescope-lens.spool.enabled') || ! config('telescope-lens.spool.schedule'))) {
            $warnings[] = 'Deferred delivery needs a real queue or a scheduled writable spool.';
        }
        foreach (['index' => DeferredTransport::connection(), 'alert' => config('telescope-lens.alerts.queue.connection') ?: config('queue.default')] as $purpose => $queue) {
            $driver = config("queue.connections.{$queue}.driver");
            if (! $driver || in_array($driver, ['sync', 'null', 'deferred', 'background'], true)) {
                $warnings[] = "Configure an asynchronous {$purpose} queue.";
            }
            if ($driver === 'database' && $storage->sharesPrimary(config("queue.connections.{$queue}.connection") ?: config('database.default'))) {
                $warnings[] = "The {$purpose} queue uses the application database.";
            }
        }
        $cache = config('cache.default');
        if (config("cache.stores.{$cache}.driver") === 'database' && $storage->sharesPrimary(config("cache.stores.{$cache}.connection") ?: config('database.default'))) {
            $warnings[] = 'Cache and locks may use the application database.';
        }
        if ((DeferredTransport::forwarding() || \DevSarto\TelescopeLens\TelescopeLens::mode() === 'agent')
            && (! HttpTransport::configured() || ! str_starts_with((string) config('telescope-lens.agent.url'), 'https://') || ! config('telescope-lens.agent.verify_tls'))) {
            $warnings[] = 'Monitor delivery requires a token, HTTPS and TLS verification.';
        }
        foreach ($warnings as $warning) {
            $this->warn($warning);
        }
        if ($warnings && $this->option('strict')) {
            return self::FAILURE;
        }

        $this->line('<options=bold>Config</>');
        $embeddingsOn = EmbeddingAvailability::configured();
        $this->components->twoColumnDetail('Vector store', $embeddingsOn ? config('telescope-lens.vector_store.driver', 'qdrant') : '<fg=gray>not used</>');
        $this->components->twoColumnDetail(
            'Embedding',
            $embeddingsOn ? config('telescope-lens.embedding.provider', '—') . ' / ' . EmbeddingModels::modelFor(EmbeddingAvailability::provider()) : '<fg=gray>none — keyword search</>'
        );
        $llmDriver = config('telescope-lens.llm.driver', '—');
        $llmModel  = config("telescope-lens.llm.{$llmDriver}.model", '—');
        $this->components->twoColumnDetail('LLM', LlmAvailability::configured() ? "{$llmDriver} / {$llmModel}" : '<fg=gray>none</>');
        // A key the app holds for itself is not a choice to send telemetry: say how to opt in.
        if (PublishedConfig::isOutdated()) {
            $this->warn('config/telescope-lens.php was published before 1.2: it reads only TELESCOPE_AI_* names and can turn AI on '
                . 'from OPENAI_API_KEY or HF_TOKEN. Update it: ' . PublishedConfig::UPDATE_HINT . '.');
        }
        foreach (array_filter([EmbeddingAvailability::optInHint(), LlmAvailability::optInHint()]) as $hint) {
            $this->line("  <fg=gray>{$hint}</>");
        }
        $this->components->twoColumnDetail(
            'Query processing',
            config('telescope-lens.query_processing.enabled') ? '<fg=green>enabled</>' : '<fg=yellow>disabled</>'
        );
        $this->components->twoColumnDetail('Route prefix', '/' . config('telescope-lens.route.prefix', 'telescope-lens'));

        // ── Connections ────────────────────────────────────────────────────
        $this->newLine();
        $this->line('<options=bold>Connections</>');

        $vectorDriver = config('telescope-lens.vector_store.driver', 'qdrant');
        $embedding    = (string) config('telescope-lens.embedding.provider', 'none');
        if (in_array($embedding, ['', 'none', 'off', 'disabled', 'null'], true)) {
            $this->components->twoColumnDetail('Vector store', '<fg=gray>not used — no embedding provider (keyword search)</>');
        } elseif ($vectorDriver === 'qdrant') {
            $qdrantUrl = config('telescope-lens.qdrant.url', 'http://localhost:6333');
            $qdrantOk  = $this->checkHttp($qdrantUrl);
            $this->components->twoColumnDetail(
                'Qdrant',
                $qdrantOk
                    ? "<fg=green>✓ reachable</>  {$qdrantUrl}"
                    : "<fg=red>✗ unreachable</>  {$qdrantUrl}"
            );
        } else {
            $this->components->twoColumnDetail('pgvector', '<fg=gray>on the "' . VectorTable::connectionName() . '" connection</>');
        }

        $this->checkApiKey('OpenAI',      'telescope-lens.llm.openai.api_key');
        $this->checkApiKey('HuggingFace', 'telescope-lens.llm.huggingface.api_key');
        $this->checkApiKey('Groq',        'telescope-lens.llm.groq.api_key');
        $this->checkApiKey('Gemini',      'telescope-lens.llm.gemini.api_key');
        $this->checkApiKey('Anthropic',   'telescope-lens.llm.anthropic.api_key');
        $this->checkApiKey('OpenRouter',  'telescope-lens.llm.openrouter.api_key');

        if (config('telescope-lens.embedding.provider') === 'ollama'
            || config('telescope-lens.llm.driver') === 'ollama') {
            $ollamaUrl = config('telescope-lens.llm.ollama.url', 'http://localhost:11434');
            $ollamaOk  = $this->checkHttp($ollamaUrl);
            $this->components->twoColumnDetail(
                'Ollama',
                $ollamaOk
                    ? "<fg=green>✓ reachable</>  {$ollamaUrl}"
                    : "<fg=red>✗ unreachable</>  {$ollamaUrl}"
            );
        }

        // ── Issues & alerts ────────────────────────────────────────────────
        $this->newLine();
        $this->line('<options=bold>Issues & Alerts</>');

        if (! config('telescope-lens.issues.enabled', true)) {
            $this->components->twoColumnDetail('Issue tracking', '<fg=yellow>disabled</>');
        } else {
            try {
                $counts = app(\DevSarto\TelescopeLens\Services\Issues\IssueRepository::class)->counts();
                $this->components->twoColumnDetail('Issues', sprintf(
                    '%s unresolved · %s resolved · %s ignored',
                    $counts['unresolved'] > 0 ? '<fg=red>' . number_format($counts['unresolved']) . '</>' : '<fg=green>0</>',
                    number_format($counts['resolved']),
                    number_format($counts['ignored'])
                ));
            } catch (\Throwable) {
                $this->components->twoColumnDetail('Issues', '<fg=yellow>tables not found — run php artisan migrate</>');
            }
        }

        $dispatcher = app(\DevSarto\TelescopeLens\Services\Alerts\AlertDispatcher::class);
        $channels   = $dispatcher->channels();
        $this->components->twoColumnDetail('Dashboard', \DevSarto\TelescopeLens\TelescopeLens::dashboardEnabled()
            ? '<fg=green>/' . trim((string) config('telescope-lens.route.prefix', 'telescope-lens'), '/') . '</>'
            : '<fg=yellow>routes are off in this environment — alert links will not open (TELESCOPE_LENS_ROUTE_PRODUCTION=true)</>');

        $this->components->twoColumnDetail('Alert channels', match (true) {
            ! config('telescope-lens.alerts.enabled', true) => '<fg=yellow>alerts disabled</>',
            $channels === []                                 => '<fg=yellow>none configured</> — set TELESCOPE_LENS_ALERT_MAIL_TO or TELESCOPE_LENS_ALERT_SLACK_WEBHOOK',
            default                                          => '<fg=green>' . implode(', ', $channels) . '</>  (try: telescope-lens:alerts:test)',
        });
        try {
            // A tracker write that timed out is never retried blindly; until someone checks, no ticket opens.
            $uncertain = $tickets->uncertain()->where('started_at', '<', now()->subMinute())->count();
            $this->components->twoColumnDetail('Ticket writes to check', $uncertain === 0
                ? '<fg=green>0</>'
                : '<fg=yellow>' . $uncertain . '</> — check the tracker, then run telescope-lens:tickets:reconcile');
        } catch (\Throwable) {
            // Not migrated yet: the Issues line above already says so.
        }
        $this->components->twoColumnDetail(
            'Release',
            app(\DevSarto\TelescopeLens\Services\ReleaseResolver::class)->current() ?: '<fg=gray>unknown — set TELESCOPE_LENS_RELEASE</>'
        );

        $indexQueue = (string) (config('telescope-lens.queue.connection') ?: config('queue.default', 'sync'));
        $this->components->twoColumnDetail('Indexing queue', $indexQueue === 'sync'
            ? '<fg=yellow>sync</> — indexing runs inside each request; use a real queue in production'
            : '<fg=green>' . $indexQueue . '</>');

        // ── Entry counts ───────────────────────────────────────────────────
        $this->newLine();
        $this->line('<options=bold>Telescope Entries</>');

        try {
            $counts = $this->telescopeQuery()
                ->selectRaw('type, count(*) as total')
                ->groupBy('type')
                ->orderByDesc('total')
                ->get();

            $rows       = [];
            $grandTotal = 0;
            foreach ($counts as $row) {
                $rows[]      = [$row->type, number_format($row->total)];
                $grandTotal += $row->total;
            }
            $rows[] = ['<options=bold>Total</>', '<options=bold>' . number_format($grandTotal) . '</>'];

            $this->table(['Type', 'Count'], $rows);

            // Vector sync status — use telescope_vectors.embedded_at, not search_text
            // (search_text is written at entry creation time; embedded_at is written by IndexBatchJob).
            if (! \DevSarto\TelescopeLens\Support\EmbeddingAvailability::configured()) {
                $this->components->twoColumnDetail('Vectors', '<fg=gray>not used — keyword search</>');
            } else try {
                $conn       = VectorTable::connectionName();
                $vectorCount = \Illuminate\Support\Facades\DB::connection($conn)
                    ->table('telescope_vectors')
                    ->whereNotNull('embedded_at')
                    ->count();
                $lastSynced = \Illuminate\Support\Facades\DB::connection($conn)
                    ->table('telescope_vectors')
                    ->whereNotNull('embedded_at')
                    ->max('embedded_at');

                $this->components->twoColumnDetail('Vectors indexed', number_format($vectorCount));

                if ($lastSynced) {
                    $this->components->twoColumnDetail(
                        'Last vector sync',
                        \Carbon\Carbon::parse($lastSynced)->diffForHumans()
                    );
                } else {
                    $this->components->twoColumnDetail(
                        'Last vector sync',
                        '<fg=yellow>never — run telescope-lens:sync-entries</>'
                    );
                }
            } catch (\Throwable) {
                $this->components->twoColumnDetail('Vectors indexed', '<fg=yellow>telescope_vectors table not found — run migrations</>');
            }
        } catch (\Throwable $e) {
            $this->components->warn('Could not query telescope_entries. Check telescope:install and run migrations.');
            if ($this->option('strict')) {
                return self::FAILURE;
            }
        }

        $this->newLine();
        return Command::SUCCESS;
    }

    private function checkHttp(string $url): bool
    {
        try {
            $parsed  = parse_url($url);
            $host    = $parsed['host'] ?? 'localhost';
            $port    = $parsed['port'] ?? 80;
            $timeout = 3;
            $socket  = @fsockopen($host, $port, $errno, $errstr, $timeout);
            if ($socket) {
                fclose($socket);
                return true;
            }
        } catch (\Throwable) {
        }
        return false;
    }

    private function checkApiKey(string $label, string $configKey): void
    {
        if (!empty(config($configKey))) {
            $this->components->twoColumnDetail("{$label} key", '<fg=green>✓ present</>');
        }
    }
}
