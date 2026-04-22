<?php

namespace DevSarto\TelescopeSarto\Commands;

use Illuminate\Console\Command;
use DevSarto\TelescopeSarto\Traits\UsesTelescopeDatabase;

class StatusCommand extends Command
{
    use UsesTelescopeDatabase;

    protected $signature = 'telescope-sarto:status';
    protected $description = 'Show Telescope Sarto health: config, connections, and entry counts.';

    public function handle(): int
    {
        $this->newLine();
        $this->line('<fg=cyan;options=bold>🧠  Telescope Sarto — Status</>');
        $this->line('<fg=gray>━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━</>');
        $this->newLine();

        // ── Config ─────────────────────────────────────────────────────────
        $this->line('<options=bold>Config</>');
        $this->components->twoColumnDetail('Vector store', config('telescope-sarto.vector_store.driver', 'qdrant'));
        $this->components->twoColumnDetail(
            'Embedding',
            config('telescope-sarto.embedding.provider', '—') . ' / ' . config('telescope-sarto.embedding.model', '—')
        );
        $llmDriver = config('telescope-sarto.llm.driver', '—');
        $llmModel  = config("telescope-sarto.llm.{$llmDriver}.model", '—');
        $this->components->twoColumnDetail('LLM', "{$llmDriver} / {$llmModel}");
        $this->components->twoColumnDetail(
            'Query processing',
            config('telescope-sarto.query_processing.enabled') ? '<fg=green>enabled</>' : '<fg=yellow>disabled</>'
        );
        $this->components->twoColumnDetail('Route prefix', '/' . config('telescope-sarto.route.prefix', 'telescope-sarto'));

        // ── Connections ────────────────────────────────────────────────────
        $this->newLine();
        $this->line('<options=bold>Connections</>');

        $vectorDriver = config('telescope-sarto.vector_store.driver', 'qdrant');
        if ($vectorDriver === 'qdrant') {
            $qdrantUrl = config('telescope-sarto.qdrant.url', 'http://localhost:6333');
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

        $this->checkApiKey('OpenAI',      'OPENAI_API_KEY');
        $this->checkApiKey('HuggingFace', 'HF_API_KEY');
        $this->checkApiKey('Groq',        'GROQ_API_KEY');
        $this->checkApiKey('Gemini',      'GEMINI_API_KEY');
        $this->checkApiKey('Anthropic',   'ANTHROPIC_API_KEY');
        $this->checkApiKey('OpenRouter',  'OPENROUTER_API_KEY');

        if (config('telescope-sarto.embedding.provider') === 'ollama'
            || config('telescope-sarto.llm.driver') === 'ollama') {
            $ollamaUrl = config('telescope-sarto.llm.ollama.url', 'http://localhost:11434');
            $ollamaOk  = $this->checkHttp($ollamaUrl);
            $this->components->twoColumnDetail(
                'Ollama',
                $ollamaOk
                    ? "<fg=green>✓ reachable</>  {$ollamaUrl}"
                    : "<fg=red>✗ unreachable</>  {$ollamaUrl}"
            );
        }

        // ── Entry counts ───────────────────────────────────────────────────
        $this->newLine();
        $this->line('<options=bold>Telescope Entries</>');

        try {
            $counts = $this->telescopeQuery()
                ->selectRaw('type, count(*) as total')
                ->groupBy('type')
                ->orderByDesc('total')
                ->get();

            $rows     = [];
            $grandTotal = 0;
            foreach ($counts as $row) {
                $rows[]      = [$row->type, number_format($row->total)];
                $grandTotal += $row->total;
            }
            $rows[] = ['<options=bold>Total</>', '<options=bold>' . number_format($grandTotal) . '</>'];

            $this->components->table(['Type', 'Count'], $rows);

            // Last sync time
            $lastSynced = $this->telescopeQuery()
                ->whereNotNull('search_text')
                ->max('created_at');

            if ($lastSynced) {
                $diff = \Carbon\Carbon::parse($lastSynced)->diffForHumans();
                $this->components->twoColumnDetail('Last synced entry', $diff);
            } else {
                $this->components->twoColumnDetail('Last synced entry', '<fg=yellow>never — run telescope-sarto:sync-entries</>');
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

    private function checkApiKey(string $label, string $envKey): void
    {
        $value = env($envKey);
        if ($value) {
            $this->components->twoColumnDetail("{$label} key", '<fg=green>✓ present</>');
        }
    }
}
