# Copilot Instructions — `devsarto/telescope-sarto`

## Purpose
Laravel Telescope extension adding AI-powered semantic search via a Qdrant vector database and an LLM intent parser. It exposes a read-only JSON API consumed by a single-page Alpine.js UI that overlays or replaces the stock Telescope interface.

---

## Architecture

```
HTTP Request
    │
    ▼
SearchController  (thin — parse request, call services, return JSON)
    ├── EntryQueryService      (all DB queries, filter building, SQL pagination)
    │       └── uses EntryFormatterService internally
    ├── EntryFormatterService  (entry → array conversion, backtrace parsing, origin extraction)
    ├── QdrantService          (vector search, family/batch lookup)
    ├── Embedder               (text → float[] via embedding API)
    ├── QueryProcessorService  (LLM intent parsing: cleaned_query + filters + time_hint)
    └── BatchExpander          (expand UUID list to full batch siblings)
```

**Rules:**
- Controller stays thin: parse HTTP request → call service → return JSON response.
- Services handle all DB queries, filtering, and formatting.
- Use constructor injection for services in the controller.
- `UsesTelescopeDatabase` trait provides `telescopeQuery()` and `getTelescopeConnection()` — both services and the controller use it.

---

## Key Constants

```php
EntryQueryService::HIDDEN_ENTRY_TYPES = [
    'query', 'log', 'gate', 'model', 'cache', 'redis', 'view', 'dump'
]
```

These types **never appear as top-level entries** in the index or search results. They are secondary/child events visible only inside batch detail views (batch-tree, sequence).

---

## Entry Types

| Category  | Types |
|-----------|-------|
| Primary   | `request`, `exception`, `job`, `command`, `mail`, `notification`, `schedule`, `event`, `client_request` |
| Secondary | `query`, `log`, `gate`, `model`, `cache`, `redis`, `view`, `dump` |

---

## Routes

Registered under the prefix defined in config (default: `/telescope-sarto`).

| Method | Path | Controller method | Purpose |
|--------|------|-------------------|---------|
| GET | `/` | `SartoPageController` | Render Alpine.js SPA |
| GET | `/search` | `SearchController::search` | AI semantic search (Qdrant + LLM) |
| GET | `/entries` | `SearchController::entries` | Classic SQL search / batch index |
| GET | `/entries/{uuid}` | `SearchController::show` | Single entry detail (external integrations) |
| GET | `/family` | `SearchController::searchByFamily` | Qdrant search by family_hash (future AI) |
| GET | `/batch` | `SearchController::searchByBatch` | Qdrant search by batch_id (future AI) |
| GET | `/batch-tree` | `SearchController::batchTree` | Batch grouped tree view |
| GET | `/sequence` | `SearchController::sequence` | Flat timeline with delta_ms + primary_uuid |
| GET | `/types` | `SearchController::types` | Type counts (excluding hidden types) |
| GET | `/tags` | `SearchController::tags` | Tag counts from telescope_entries_tags |

> `/tags` is not called from the frontend SPA — it exists for external tooling.

---

## Database

- Reads from Laravel Telescope's `telescope_entries` and `telescope_entries_tags` tables.
- Connection is configurable via `telescope.storage.database.connection` (falls back to `database.default`).
- All queries go through `UsesTelescopeDatabase::telescopeQuery()`.

---

## Batch View (Index)

Always ON when `index_only=true`. Returns one representative entry per `batch_id`, prioritised as:

```
request > job > command > schedule > exception > (first seen)
```

Standalone entries (null `batch_id`) are included as-is. Pagination uses a `MIN(sequence)` cursor (`_batch_cursor`) for consistency across batches with many index entries.

---

## AI Search Flow

Only triggered when the user selects **Semantic** mode AND provides a query (`/search?q=...`):

1. `QueryProcessorService::process()` — LLM parses raw query into `cleaned_query`, `filters`, `time_hint`, `exclude`
2. `Embedder::embed()` — converts `cleaned_query` to a float vector
3. `QdrantService::search()` — nearest-neighbour search with payload filters
4. `BatchExpander::expand()` — optionally expands UUID list to full batch siblings
5. `EntryQueryService::fetchEntriesWithDetails()` — hydrates entries from DB, re-applies SQL filters

On any pipeline failure → falls back to `EntryQueryService::fallbackSearch()` (SQL LIKE on `content`).

---

## Classic Search

`/entries?q=...` — SQL `LIKE` on the `content` column, always excluding `HIDDEN_ENTRY_TYPES`.

---

## Timeline (sequence endpoint)

`/sequence?batch_id=...` returns all batch entries sorted ASC by sequence, with:

- `delta_ms` — sub-second offset from the first event
- `duration_own_ms` — entry's own execution time (queries: `time`, requests: `duration`)
- `origin` — first app-code `file:line` from the backtrace
- `is_slow`, `duplicate_count`, `is_n_plus_one` — query performance flags
- `primary_uuid` — UUID of the main entry (request/job/command/schedule/exception, fallback to first)

---

## Frontend

Single Alpine.js SPA in `resources/views/sarto-page.blade.php` (~1700 lines). **Do not modify this file** unless intentional — all route and API contract changes must remain backward compatible with it.

---

## Tests

```bash
./vendor/bin/pest --no-coverage
```

79 tests, 239 assertions. All must pass after any change.

**DO NOT:**
- Break existing tests
- Show `HIDDEN_ENTRY_TYPES` at the top level (index/search)
- Change public controller method signatures: `search`, `entries`, `show`, `searchByFamily`, `searchByBatch`, `batchTree`, `sequence`, `types`

---

## Config

Published to `config/telescope-sarto.php`. Key options:
- `rate_limit.search` — max AI search requests per minute (default: 100)
- `batch_expansion.enabled` — whether to expand Qdrant results to full batches (default: true)
- `batch_expansion.max_siblings` — cap on siblings added per expansion (default: 50)
