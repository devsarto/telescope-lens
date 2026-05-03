# Telescope Lens

> A modern operator dashboard, semantic search, and **MCP server for AI assistants** built on top of Laravel Telescope.

Keep Telescope as your source of truth. Add a faster UI, a smarter search, and let your AI coding CLI query your telemetry directly.

[![Tests](https://img.shields.io/badge/tests-150%20passed-success)]() [![Laravel](https://img.shields.io/badge/Laravel-10%20%7C%2011%20%7C%2012-red)]() [![PHP](https://img.shields.io/badge/PHP-%5E8.2-777BB4)]() [![License](https://img.shields.io/badge/license-MIT-blue)]()

---

## What you get

- **Modern SPA dashboard** at `/telescope-lens` — batch tree, waterfall timeline, performance panel, AI explain, dark mode
- **Hybrid search** — keyword (SQL `LIKE`) or natural language (vector + LLM intent parsing)
- **Batch lifecycle view** — every query/log/event/exception that happened in one request, ordered by `delta_ms`, with N+1 detection and slow flags
- **MCP server** — let Claude Code, Cursor, Copilot, opencode, Continue, etc. query your Telescope data with `@telescope-lens …`
- **Graceful degradation** — every AI feature falls back silently to SQL. The package is fully usable with zero AI infrastructure.

---

## Screenshots

### Dashboard overview

<!-- Screenshot: full lens page — search bar, filters, entry list, dark mode -->
![Telescope Lens dashboard](docs/screenshots/01-lens-overview.png)

---

### Batch timeline

<!-- Screenshot: waterfall timeline ordered by delta_ms — entries with origin file:line, slow flags, N+1 badges -->
![Batch timeline](docs/screenshots/02-timeline.png)

---

### Performance tab

<!-- Screenshot: performance panel — N+1 detection, slow query list, memory peak, AI Explain output -->
![Performance tab](docs/screenshots/03-performance.png)

---

### MCP in your AI CLI

<!-- Screenshot: AI CLI (e.g. Claude Code / Cursor / Copilot) receiving @telescope-lens results -->
![MCP in AI CLI](docs/screenshots/04-mcp.png)

---

## Install in 60 seconds

### Classic mode (no AI required)

```bash
composer require devsarto/telescope-lens
php artisan telescope-lens:install --quick
```

Open `/telescope-lens`. Done.

### AI mode (semantic search + NL queries)

```bash
composer require devsarto/telescope-lens
php artisan telescope-lens:install        # interactive — picks vector store, embedding, LLM
php artisan telescope-lens:sync-entries   # backfill existing entries
```

The installer wires `pgvector` (if your DB is Postgres) or `qdrant` and an Ollama / OpenAI / Anthropic / Gemini / Groq / OpenRouter / HuggingFace provider — all interactively.

> **Local-only zero-cost setup:** pick `pgvector` + `ollama` (no API keys, no external calls).

---

## MCP — use Telescope from your AI CLI

```bash
php artisan telescope-lens:mcp-install
```

Auto-detects Claude Desktop, Claude Code, Cursor, Continue (VS Code / JetBrains), opencode and Copilot. Backs up existing config, merges in the Telescope Lens server.

Then in your AI CLI:

```
@telescope-lens give me the latest failed jobs for user id 1, except auth requests
@telescope-lens slow queries last 6h hitting orders over 200ms
@telescope-lens explain batch 9c8e2-... — what went wrong?
@telescope-lens find batches semantically similar to 7af3...
```

### MCP tools

| Tool | What it does |
|---|---|
| `search_telescope_entries` | Hybrid search (vector + SQL filters). The Swiss-army knife. |
| `get_telescope_entry` | Full detail of one entry by UUID. |
| `get_recent_exceptions` | Latest exceptions, filterable by class / user / time. |
| `list_entry_types` | Counts per entry type — discovery helper. |
| `get_batch` | Everything that happened in one request/job (by `batch_id`). |
| `get_sequence` | Full timeline with `delta_ms`, N+1 detection, slow flags, memory totals. |
| `get_slow_queries` | Slowest queries with `min_ms` threshold + time range. |
| `find_similar_batches` | Semantic similarity over batches — finds recurring patterns. |

### Key filters (`search_telescope_entries`)

`type`, `time_range` (e.g. `1h`, `24h`, `7d`), `user_id`, `status`, `method`, `uri_contains`, `sql_contains`, `exception_class`, `level`, `slow`, `tag`, `limit` — all AND-combined. Fully parameterised; prompt injection is not possible.

### Health check

```bash
php artisan telescope-lens:mcp-server --health-check
php artisan telescope-lens:status
```

### Manual snippet (any other MCP client)

```json
{
  "mcpServers": {
    "telescope-lens": {
      "command": "php",
      "args": ["artisan", "telescope-lens:mcp-server"],
      "cwd": "/absolute/path/to/your/laravel/app"
    }
  }
}
```

📖 **Full guide:** [`docs/MCP_USAGE.md`](docs/MCP_USAGE.md) — all 8 tools, all 14 filters, power patterns, troubleshooting.

---

## Architecture (one diagram)

```mermaid
flowchart LR
    Browser((Browser)) --> SPA[Alpine SPA]
    AI((AI Assistant)) -- stdio JSON-RPC --> MCP[mcp-server]
    SPA --> SC[SearchController]
    MCP --> SC
    SC --> EQ[EntryQueryService<br/>SQL filters]
    SC --> QP[QueryProcessor<br/>LLM intent]
    SC --> Emb[Embedder]
    SC --> VS{{VectorStore}}
    VS -. implements .- Qd[Qdrant]
    VS -. implements .- Pg[pgvector]
    EQ --> DB[(telescope_entries)]
    Telescope[Telescope::afterStoring] --> Listener
    Listener --> Job[IndexBatchJob<br/>queued]
    Job --> Emb
    Job --> VS
    Job --> DB
```

📖 **Deep dive:** [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md) — flow diagrams, class diagram, failure semantics, security boundaries.

---

## Commands

| Command | Purpose |
|---|---|
| `telescope-lens:install [--quick]` | Interactive (or non-interactive) install |
| `telescope-lens:configure [--embedding\|--llm\|--vector-store]` | Reconfigure providers |
| `telescope-lens:status` | Config + connectivity + counts |
| `telescope-lens:sync-entries [--fresh] [--limit=N] [--type=...]` | Backfill / re-embed |
| `telescope-lens:prune [--keep=N] [--before="..."]` | Trim vectors |
| `telescope-lens:mcp-server [--health-check]` | JSON-RPC stdio server for AI CLIs |
| `telescope-lens:mcp-install [--client=...] [--print]` | Auto-wire the MCP into your CLIs |

---

## API reference

Default prefix: `/telescope-lens`

| Method | Endpoint | Purpose |
|---|---|---|
| `GET` | `/` | SPA dashboard |
| `GET` | `/entries` | SQL retrieval — filters + cursor pagination |
| `GET` | `/entries/{uuid}` | Single entry + same-batch siblings |
| `GET` | `/search` | Semantic search (falls back to SQL on any AI failure) |
| `GET` | `/search/similar` | Batches similar to `?batch_id=…` (requires AI) |
| `GET` | `/batch-tree` | Grouped batch lifecycle |
| `GET` | `/sequence` | Timeline with `delta_ms`, `memory_kb`, `traceparent` |
| `GET` | `/batches/{batchId}/explain` | N+1, slow queries, memory peak, severity |
| `GET` | `/types` | Entry-type counts |
| `GET` | `/tags` | Tag counts |

### Examples

```http
GET /telescope-lens/entries?type=exception&time_range=1h&limit=50
GET /telescope-lens/entries?type=query&slow=true&time_range=24h
GET /telescope-lens/search?q=payment+retries+timing+out+after+deploy
GET /telescope-lens/sequence?batch_id=<uuid>
GET /telescope-lens/batches/<uuid>/explain
GET /telescope-lens/search/similar?batch_id=<uuid>&limit=5
```

---

## Configuration cheatsheet

```dotenv
# ── Track A (no AI) ─ classic SQL search; nothing else needed.

# ── Track B (AI) ─ pick a vector store + embedding + LLM.
TELESCOPE_VECTOR_STORE=pgvector            # or qdrant
TELESCOPE_AI_EMBEDDING_PROVIDER=ollama     # or hf_api, custom, auto
TELESCOPE_AI_PROVIDER=ollama               # or openai, anthropic, openrouter, groq, gemini, huggingface

# Examples
OPENAI_API_KEY=sk-...
ANTHROPIC_API_KEY=sk-ant-...
HF_API_KEY=hf_...
QDRANT_HOST=localhost
QDRANT_PORT=6333
QDRANT_API_KEY=
```

Full reference: [`config/telescope-lens.php`](config/telescope-lens.php).

---

## Reliability guarantees

- Vector store down → semantic endpoints return empty; SQL endpoints unaffected
- LLM parse fails → silent fallback to SQL `LIKE`; no 5xx
- `TelescopeListener` wraps all embedding/vector work in `try/catch` — never breaks Telescope's `afterStoring` chain
- `sync-entries` is idempotent via `content_hash`; `--fresh` forces full re-embed
- `HIDDEN_ENTRY_TYPES` (`query`, `log`, `gate`, `model`, `cache`, `redis`, `view`, `dump`) never appear at top-level — only inside batch/sequence

---

## Requirements

| Component | Version |
|---|---|
| PHP | `^8.2` |
| Laravel | `10 / 11 / 12` |
| Laravel Telescope | `^4 / ^5 / ^6` |
| pgvector or Qdrant | Optional — for semantic search |
| LLM provider | Optional — for natural-language query parsing |

---

## Testing

```bash
./vendor/bin/pest --no-coverage
```

150 tests, 517 assertions. SQLite `:memory:` via Orchestra Testbench. All HTTP mocked — zero network calls.

---

## Documentation

- [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md) — flow diagrams, class diagram, failure semantics, security boundaries
- [`docs/MCP_USAGE.md`](docs/MCP_USAGE.md) — MCP tool reference, prompt examples, power patterns
- [`docs/mcp/SETUP.md`](docs/mcp/SETUP.md) — manual MCP wiring per client
- [`AGENTS.md`](AGENTS.md) — guidance for AI agents working on this codebase
- [`CHANGELOG.md`](CHANGELOG.md) — release notes

---

## License

MIT
