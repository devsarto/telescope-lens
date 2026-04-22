# Telescope Sarto

Production-focused Laravel Telescope extension with a modern SPA UI, advanced filtering, and optional AI semantic search.

Built for teams that already use Telescope and want faster incident/debug workflows without changing their app instrumentation.

---

## Why this package

- Keep Telescope as source of truth (`telescope_entries`, `telescope_entries_tags`)
- Add a better operator UI (`/telescope-sarto`) for timeline + batch investigation
- Use AI only where it adds value (semantic retrieval + natural language parsing)
- Preserve a reliable non-AI mode for environments without Qdrant/LLM

---

## Feature matrix (with and without AI)

| Capability | Works without AI | Works with AI enabled | Notes |
|---|---:|---:|---|
| SPA dashboard (`/telescope-sarto`) | ✅ | ✅ | Alpine.js UI with batch tree + sequence timeline |
| Classic keyword search (`/entries?q=`) | ✅ | ✅ | SQL `LIKE` on Telescope content |
| Structured filters (`type`, `tag`, `time_range`, etc.) | ✅ | ✅ | DB-backed filters via `EntryQueryService` |
| Batch tree + sequence timeline | ✅ | ✅ | Full batch lifecycle analysis |
| Semantic vector search (`/search?q=`) | ❌ | ✅ | Requires vector store + embedding provider |
| Natural language intent parsing | ❌ | ✅ | Requires LLM provider (`llm.driver`) |
| AI query fallback behavior | ✅ | ✅ | Falls back to classic SQL search on AI pipeline failure |
| Real-time ingestion hook (`Telescope::afterStoring`) | ✅ | ✅ | Active in both modes; AI mode enriches vectors |

---

## Architecture at a glance

```text
HTTP Request
    -> SearchController (thin)
       -> EntryQueryService      (DB filters + pagination)
       -> EntryFormatterService  (entry shaping + trace/origin extraction)
       -> QueryProcessorService  (LLM intent parsing; optional)
       -> Embedder               (text -> vector; optional)
       -> QdrantService          (vector retrieval; optional)
       -> BatchExpander          (batch sibling expansion)
```

The package is designed so classic read paths remain usable even when AI dependencies are unavailable.

---

## Requirements

| Component | Version |
|---|---|
| PHP | `^8.1` |
| Laravel | `9 / 10 / 11 / 12 / 13` |
| Laravel Telescope | `^4 / ^5 / ^6` |
| Qdrant | Optional, for semantic search |
| LLM provider | Optional, for natural-language query parsing |

---

## Installation

### Track A: Classic mode (no AI infrastructure)

Use this when you want the SPA, timeline, and SQL-based search/filtering only.

```bash
composer require devsarto/telescope-sarto
php artisan telescope-sarto:install --quick
php artisan migrate
```

Open:

```text
/telescope-sarto
```

### Track B: AI-enabled mode (semantic search + NL queries)

1. Start Qdrant (or use Qdrant Cloud)

```bash
docker run -d --name qdrant -p 6333:6333 qdrant/qdrant
```

2. Install package

```bash
composer require devsarto/telescope-sarto
```

3. Run guided setup

```bash
php artisan telescope-sarto:install
```

4. Backfill existing entries

```bash
php artisan telescope-sarto:sync-entries
```

### Local development install (path repo)

For working on the package from a host app:

```json
{
  "repositories": [
    {
      "type": "path",
      "url": "../telescope-ai",
      "options": { "symlink": true }
    }
  ]
}
```

Then:

```bash
composer require --dev devsarto/telescope-sarto:dev-main
```

---

## Usage

### 1. Open the UI

Go to:

```text
/telescope-sarto
```

### 2. Choose query mode based on intent

- **Classic**: deterministic SQL keyword + filters
- **Semantic**: embedding retrieval + optional LLM intent parsing

### 3. Typical production workflows

1. Incident triage: `/entries?type=exception&time_range=1h`
2. Slow DB hunt: `/entries?type=query&slow=true&time_range=24h`
3. User-specific trace: `/entries?user_id=123`
4. Semantic exploration: `/search?q=payment retries timing out after deploy`

---

## Commands

| Command | Purpose |
|---|---|
| `php artisan telescope-sarto:install` | Interactive install + provider/vector setup |
| `php artisan telescope-sarto:install --quick` | Non-interactive defaults (good for CI/dev bootstrap) |
| `php artisan telescope-sarto:configure` | Reconfigure providers/vector store after install |
| `php artisan telescope-sarto:configure --embedding` | Reconfigure embedding provider only |
| `php artisan telescope-sarto:configure --llm` | Reconfigure LLM provider only |
| `php artisan telescope-sarto:configure --vector-store` | Reconfigure vector store only |
| `php artisan telescope-sarto:status` | Show config + connectivity + entry counts |
| `php artisan telescope-sarto:sync-entries` | Backfill entries into vector store |
| `php artisan telescope-sarto:sync-entries --fresh` | Force re-embed entries even if already synced |
| `php artisan telescope-sarto:sync-entries --limit=1000` | Sync only N most recent entries |
| `php artisan telescope-sarto:sync-entries --type=request,exception` | Sync selected entry types |
| `php artisan telescope-sarto:prune` | Interactive prune wizard |
| `php artisan telescope-sarto:prune --keep=50000` | Keep only most recent N vectors |
| `php artisan telescope-sarto:prune --before="30 days ago"` | Delete vectors older than date expression |
| `php artisan telescope-sarto:mcp-server` | Start MCP JSON-RPC bridge for external tooling |

---

## Configuration quick reference

### Core mode toggles

| Env key | Meaning |
|---|---|
| `TELESCOPE_VECTOR_STORE` | `qdrant` or `pgvector` |
| `TELESCOPE_AI_QUERY_PROCESSING` | Enables/disables LLM query parsing |
| `TELESCOPE_AI_ROUTE_PREFIX` | Route prefix (default: `telescope-sarto`) |

### Provider defaults

| Env key | Meaning |
|---|---|
| `TELESCOPE_AI_PROVIDER` | Optional shortcut to default both embedding + LLM provider |
| `TELESCOPE_AI_EMBEDDING_PROVIDER` | Explicit embedding provider |
| `TELESCOPE_AI_LLM_DRIVER` | Explicit LLM provider |

### Embedding model key

- Preferred: `TELESCOPE_AI_EMBED_MODEL`
- Backward-compatible alias still supported: `TELESCOPE_AI_EMBEDDING_MODEL`

### Example: shared provider

```dotenv
TELESCOPE_AI_PROVIDER=openai
OPENAI_API_KEY=sk-...
```

### Example: split providers

```dotenv
TELESCOPE_AI_EMBEDDING_PROVIDER=huggingface
HF_API_KEY=hf_...

TELESCOPE_AI_LLM_DRIVER=openai
OPENAI_API_KEY=sk-...
```

---

## API overview (concise)

Default prefix: `/telescope-sarto`

| Endpoint | Purpose |
|---|---|
| `GET /` | Render SPA page |
| `GET /entries` | Classic retrieval with SQL filters |
| `GET /entries/{uuid}` | Single entry details + related context |
| `GET /search?q=...` | Semantic search pipeline (with fallback) |
| `GET /batch-tree?batch_id=...` | Grouped batch lifecycle view |
| `GET /sequence?batch_id=...` | Ordered timeline (`delta_ms`, performance hints) |
| `GET /types` | Type counts |
| `GET /tags` | Tag counts |
| `GET /family?family_hash=...` | Vector-family lookup |
| `GET /batch?batch_id=...` | Vector batch lookup |

High-value examples:

```text
GET /telescope-sarto/entries?type=exception&time_range=24h&limit=50
GET /telescope-sarto/search?q=failed%20jobs%20after%20deploy
GET /telescope-sarto/sequence?batch_id=<uuid>
```

---

## Reliability and fallback behavior

- If Qdrant is unavailable, semantic retrieval is unavailable, but classic endpoints remain usable.
- If LLM parsing fails or is disabled, search falls back to classic SQL matching.
- `sync-entries` is safe to rerun; use `--fresh` only when forcing re-embeds.
- Hidden secondary Telescope types are excluded from top-level index/search responses and shown in batch/sequence context.

---

## Screenshot placeholders

Create images under `docs/screenshots/` using these names:

| File | Intent | Suggested caption |
|---|---|---|
| `docs/screenshots/01-home-overview.png` | Main dashboard with filters + results list | `Telescope Sarto dashboard overview` |
| `docs/screenshots/02-ai-search-results.png` | Semantic mode query and ranked results | `Semantic search with natural-language query` |
| `docs/screenshots/03-batch-tree.png` | Right-side grouped batch panel | `Batch tree: request lifecycle grouped by type` |
| `docs/screenshots/04-sequence-timeline.png` | Sequence endpoint/timeline visual | `Execution timeline with relative deltas` |
| `docs/screenshots/05-entry-detail.png` | Single entry detail panel + metadata | `Deep entry inspection with related context` |

Markdown slots (replace once images exist):

```md
![Telescope Sarto dashboard overview](docs/screenshots/01-home-overview.png)
![Semantic search with natural-language query](docs/screenshots/02-ai-search-results.png)
![Batch tree: request lifecycle grouped by type](docs/screenshots/03-batch-tree.png)
![Execution timeline with relative deltas](docs/screenshots/04-sequence-timeline.png)
![Deep entry inspection with related context](docs/screenshots/05-entry-detail.png)
```

---

## Testing

```bash
./vendor/bin/pest --no-coverage
```

---

## License

MIT
