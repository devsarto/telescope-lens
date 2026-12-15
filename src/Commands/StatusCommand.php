<?php

namespace DevSarto\TelescopeLens\Commands;

use Illuminate\Console\Command;
use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;

class StatusCommand extends Command
{
    use UsesTelescopeDatabase;

    protected $signature = 'telescope-lens:status';
    protected $description = 'Show Telescope Lens health: config, connections, and entry counts.';

    public function handle(): int
    {
        $this->newLine();
        $this->line('<fg=cyan;options=bold>🧠  Telescope Lens — Status</>');
        $this->line('<fg=gray>━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━</>');
        $this->newLine();

        // ── Config ─────────────────────────────────────────────────────────
        $this->line('<options=bold>Config</>');
        $embeddingsOn = \DevSarto\TelescopeLens\Support\EmbeddingAvailability::configured();
        $this->components->twoColumnDetail('Vector store', $embeddingsOn ? config('telescope-lens.vector_store.driver', 'qdrant') : '<fg=gray>not used</>');
        $this->components->twoColumnDetail(
            'Embedding',
            $embeddingsOn ? config('telescope-lens.embedding.provider', '—') . ' / ' . config('telescope-lens.embedding.model', '—') : '<fg=gray>none — keyword search</>'
        );
        $llmDriver = config('telescope-lens.llm.driver', '—');
        $llmModel  = config("telescope-lens.llm.{$llmDriver}.model", '—');
        $this->components->twoColumnDetail('LLM', "{$llmDriver} / {$llmModel}");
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
            $this->components->twoColumnDetail('pgvector', '<fg=green>✓ (uses app DB connection)</>');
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
            : '<fg=yellow>routes are off in this environment — alert links will not open (TELESCOPE_AI_ROUTE_PRODUCTION=true)</>');

        $this->components->twoColumnDetail('Alert channels', match (true) {
            ! config('telescope-lens.alerts.enabled', true) => '<fg=yellow>alerts disabled</>',
            $channels === []                                 => '<fg=yellow>none configured</> — set TELESCOPE_LENS_ALERT_MAIL_TO or TELESCOPE_LENS_ALERT_SLACK_WEBHOOK',
            default                                          => '<fg=green>' . implode(', ', $channels) . '</>  (try: telescope-lens:alerts:test)',
        });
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
                $conn       = $this->getTelescopeConnection();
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
            $this->components->warn('Could not query telescope_entries: ' . $e->getMessage());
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
