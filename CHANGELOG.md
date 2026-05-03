# Changelog

All notable changes to `devsarto/telescope-lens` are documented here.

---

## [Unreleased]

### Added

- `EmbedderContract` interface (`DevSarto\TelescopeLens\Contracts\EmbedderContract`) — type-hint against this for easier mocking and future provider swaps.
- `LLMProvider` interface (`DevSarto\TelescopeLens\Contracts\LLMProvider`) — `chat(string $system, string $user, int $maxTokens): string`. Bound to `LLMAdapter` in the container.
- `FilterBuilder` service (`DevSarto\TelescopeLens\Services\FilterBuilder`) — all filter-building, time-range, and Qdrant filter-conversion logic in one place.
- `BatchViewService` service (`DevSarto\TelescopeLens\Services\BatchViewService`) — batch index, cursor pagination, batch-tree, and sequence/timeline queries.
- `SourceMapResolver` service (`DevSarto\TelescopeLens\Services\SourceMapResolver`) — PHP tokenizer logic extracted from `EntryFormatterService`; caches per instance.
- `src/Services/LLM/` — seven provider classes (`OpenAIProvider`, `AnthropicProvider`, `OpenRouterProvider`, `OllamaProvider`, `HuggingFaceProvider`, `GroqProvider`, `GeminiProvider`) each implementing `LLMProvider`. `LLMAdapter` dispatches to them.
- `src/Enums/EntryType.php` — backed string enum replacing all `HIDDEN_ENTRY_TYPES` duplication; provides `isHidden()`, `isPrimary()`, `hiddenValues()`, `primaryValues()`.
- `src/Dtos/SearchIntent.php` — readonly DTO for LLM query intent (`cleanedQuery`, `filters`, `timeHint`, `exclude`); `fromArray()` named constructor.
- `src/Dtos/VectorPoint.php` — readonly DTO for vector upsert unit (`uuid`, `vector`, `payload`); `toArray()` for serialization.
- `src/Dtos/BatchContext.php` — readonly DTO encapsulating the dispatch/execution batch duality for async jobs.

### Changed

- `Embedder` now implements `EmbedderContract`. HTTP client initialisation is lazy (deferred to first `embed()` call). Fixed state-mutation bug in `embedWithAutoDetection()`.
- `EntryQueryService` constructor injects `FilterBuilder` and `BatchViewService` directly; no intermediate delegate layer.
- `SearchController` and `McpServerCommand` inject `FilterBuilder` and `BatchViewService` directly via constructor.
- `QueryProcessorService::process()` now returns `SearchIntent` instead of a raw `array`.
- `VectorStore` contract and all implementations (`QdrantService`, `PgvectorService`) accept `VectorPoint[]` in `upsertBatch`.
- `IndexBatchJob` uses `new VectorPoint(...)` construction and reads `md5()` of `search_text` for idempotency.
- `IndexBatchJob` strips payload to non-PII fields: `uuid`, `type`, `batch_id`, `family_hash`, `created_at`, `should_display_on_index`.
- `LLMAdapter` uses the `ALLOWED_FILTER_KEYS` whitelist to reject LLM-injected keys before they reach `buildFilters()`.
- `EntryFormatterService` constructor requires `SourceMapResolver` (container-resolved).
- `UsesTelescopeDatabase::telescopeQuery()` now accepts an optional `$table` parameter (default: `telescope_entries`).

---

## [2.0.0] — 2026-04-28

### Breaking changes

- **Routes removed:** `/family` and `/batch` endpoints have been removed. Use `/batch-tree` and `/sequence` instead.
- **Vector point ID semantics changed:** vectors are now indexed at batch granularity using `batch_id` as the point ID (previously entry UUID). If you have an existing `telescope_vectors` table or Qdrant collection from `1.x`, you must drop and recreate it and rerun `sync-entries`.
- **pgvector index changed from IVFFlat → HNSW.** Migration 2 handles the upgrade path automatically.
- **Default vector store changed from `qdrant` → `pgvector`.**
- **PHP minimum raised from `^8.1` → `^8.2`.**
- `BatchExpander` class removed. Batch sibling expansion is now handled inline in `EntryQueryService`.

---

### Added

#### SPA (v2.0)
- URL state sync via `pushState` / `popstate` — shareable search URLs.
- Keyboard shortcuts: `/` focuses the search input, `Esc` closes the detail panel, `j`/`k` navigate the result list.
- **"✨ Similar" tab** in the detail panel — finds semantically similar batches via ANN search.
- AI mode pill now shows a tooltip when AI is not configured instead of silently hiding the button.
- `AI_AVAILABLE` JavaScript constant injected server-side from `LensPageController`.
- Empty-state "Clear filters & reset" button.
- Version badge updated to `v2.0`.

#### Backend — new endpoints
- `GET /search/similar?batch_id=…&limit=…` — find batches similar to a given batch via vector search.
- `GET /batches/{batchId}/explain` — structured performance analysis: duration, peak memory, N+1 groups, slow queries, with per-issue severity (`high` / `medium` / `info`).

#### Sequence / batch enrichment
- `sequence` entries now include `memory_kb` (Telescope stores MB; converted to KB), `traceparent` (W3C trace-context / `trace_id`), and `queue_wait_ms` (for job entries with `queued_at`).
- `buildSequence` summary now includes `peak_memory_kb` and `type_counts` (entry count per type in batch).

#### Vector store
- **pgvector HNSW index** (`vector_cosine_ops`) — faster ANN at scale, no `lists` tuning required.
- `content_hash` and `embedded_at` columns on `telescope_vectors` — enable idempotent re-sync and resume checkpointing.
- Btree indexes on `batch_id`, `type`, `created_at`, `should_display_on_index`.
- Migration 2 includes an upgrade path from IVFFlat (`DROP INDEX IF EXISTS … CREATE INDEX`).

#### Ingestion pipeline
- `TelescopeListener` now dispatches a queued `IndexBatchJob` instead of embedding inline. Embedding latency no longer adds to request response time.
- `IndexBatchJob` is idempotent: skips re-embedding if `content_hash` matches the stored vector.
- Synthetic single-entry batch support: standalone entries (no siblings) are indexed with their own UUID as `batch_id`.

#### `sync-entries` command
- Resume checkpoint via `embedded_at` — reruns from where they left off after interruption.
- Orphan prune: removes `telescope_vectors` rows whose `telescope_entries` record has been deleted.
- `--sync` flag: only sync missing vectors without pruning orphans.

#### MCP server
- Three new tools: `get_sequence`, `get_slow_queries`, `find_similar_batches`.
- `tools/list` now returns all 8 tools with full input schemas.
- `serverInfo.version` updated to `2.0.0`.
- `LLMAdapter::SYSTEM_PROMPT` fully rewritten with all filter keys, types, and examples documented.

#### `GeneratesSearchText` trait
- Fully rewritten with rich per-type semantic anchors: `userAnchor`, `slow query`, `level=error`, `exit=N`, file+line for query/exception, queue connection/name for jobs, schedule frequency/description.

#### Testing
- 102 tests, 312 assertions (up from 79 / 239).
- New test files: `ExplainBatchTest`, `SearchSimilarTest`, `SequenceEnrichmentTest`.
- `LensPageController` `$ai_available` variable coverage added to `PageTest`.

### Fixed
- `VectorStore::search` call in `searchSimilar` was passing `$limit` as `$filters` (positional mismatch). Fixed to `search($vector, [], [], $limit)`.
- `TelescopeListener` no longer has constructor dependencies — avoids container resolution failures on apps with custom Telescope storage.
- `InstallCommand` publish steps are now non-destructive (guards with `--force` prompts).

### Changed
- Default LLM driver changed from `none` → `ollama` in `TelescopeLensServiceProvider`.
- `QdrantService` concrete class alias removed from service provider — bind via `VectorStore` contract only.
- `LLMAdapter` `exclude` field changed from object to array in the SYSTEM_PROMPT contract.
- `LLMAdapter` `time_hint` now supports `15m` and `6h` options.

---

## [1.x]

Initial release. See git history for details.
