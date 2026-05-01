# Telescope-Sarto

> A modern operator dashboard, semantic search, and **MCP server for AI assistants** built on top of Laravel Telescope.

Keep Telescope as your source of truth. Add a faster UI, a smarter search, and let your AI coding CLI query your telemetry directly.

[![Tests](https://img.shields.io/badge/tests-131%20passed-success)]() [![Laravel](https://img.shields.io/badge/Laravel-10%20%7C%2011%20%7C%2012-red)]() [![PHP](https://img.shields.io/badge/PHP-%5E8.2-777BB4)]() [![License](https://img.shields.io/badge/license-MIT-blue)]()

---

## What you get

- **Modern SPA dashboard** at `/telescope-sarto` — batch tree, waterfall timeline, performance panel, AI explain, dark mode
- **Hybrid search** — keyword (SQL `LIKE`) or natural language (vector + LLM intent parsing)
- **Batch lifecycle view** — every query/log/event/exception that happened in one request, ordered by `delta_ms`, with N+1 detection and slow flags
- **MCP server** — let Claude Code, Cursor, Copilot, opencode, Continue, etc. query your Telescope data with `@telescope-sarto …`
- **Graceful degradation** — every AI feature falls back silently to SQL. The package is fully usable with zero AI infrastructure.

---

## Screenshots

> _Replace these placeholders with PNGs in `docs/screenshots/`._

| | |
|---|---|
| **Batch tree + filters** | **Waterfall timeline with origins** |
| ![Batch tree](docs/screenshots/01-batch-tree.png) | ![Waterfall](docs/screenshots/02-timeline-waterfall.png) |
| **Performance tab — N+1, slow queries, AI Explain** | **Entry detail with stack trace + source preview** |
| ![Performance](docs/screenshots/03-performance.png) | ![Detail](docs/screenshots/04-entry-detail.png) |
| **Semantic search results** | **MCP in your AI CLI** |
| ![Semantic search](docs/screenshots/05-search.png) | ![MCP](docs/screenshots/06-mcp.png) |

---

## Install in 60 seconds

### Classic mode (no AI required)

```bash
composer require devsarto/telescope-sarto
php artisan telescope-sarto:install --quick
```

Open `/telescope-sarto`. Done.

### AI mode (semantic search + NL queries)

```bash
composer require devsarto/telescope-sarto
php artisan telescope-sarto:install        # interactive — picks vector store, embedding, LLM
php artisan telescope-sarto:sync-entries   # backfill existing entries
```

The installer wires `pgvector` (if your DB is Postgres) or `qdrant` and an Ollama / OpenAI / Anthropic / Gemini / Groq / OpenRouter / HuggingFace provider — all interactively.

> **Local-only zero-cost setup:** pick `pgvector` + `ollama` (no API keys, no external calls).

---

## MCP — use Telescope from your AI CLI

```bash
php artisan telescope-sarto:mcp-install
```

Auto-detects Claude Desktop, Claude Code, Cursor, Continue (VS Code / JetBrains), opencode and Copilot. Backs up existing config, merges in the Telescope-Sarto server.

Then in your AI CLI:

```
@telescope-sarto give me the latest failed jobs for user id 1, except auth requests
@telescope-sarto slow queries last 6h hitting orders over 200ms
@telescope-sarto explain batch 9c8e2-... — what went wrong?
@telescope-sarto find batches semantically similar to 7af3...
```

📖 **Full guide:** [`docs/MCP_USAGE.md`](docs/MCP_USAGE.md) — 8 tools, 14 filters, power patterns.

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
| `telescope-sarto:install [--quick]` | Interactive (or non-interactive) install |
| `telescope-sarto:configure [--embedding\|--llm\|--vector-store]` | Reconfigure providers |
| `telescope-sarto:status` | Config + connectivity + counts |
| `telescope-sarto:sync-entries [--fresh] [--limit=N] [--type=...]` | Backfill / re-embed |
| `telescope-sarto:prune [--keep=N] [--before="..."]` | Trim vectors |
| `telescope-sarto:mcp-server [--health-check]` | JSON-RPC stdio server for AI CLIs |
| `telescope-sarto:mcp-install [--client=...] [--print]` | Auto-wire the MCP into your CLIs |

---

## API reference

Default prefix: `/telescope-sarto`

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
GET /telescope-sarto/entries?type=exception&time_range=1h&limit=50
GET /telescope-sarto/entries?type=query&slow=true&time_range=24h
GET /telescope-sarto/search?q=payment+retries+timing+out+after+deploy
GET /telescope-sarto/sequence?batch_id=<uuid>
GET /telescope-sarto/batches/<uuid>/explain
GET /telescope-sarto/search/similar?batch_id=<uuid>&limit=5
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

Full reference: [`config/telescope-sarto.php`](config/telescope-sarto.php).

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

131 tests, 419 assertions. SQLite `:memory:` via Orchestra Testbench. All HTTP mocked — zero network calls.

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
