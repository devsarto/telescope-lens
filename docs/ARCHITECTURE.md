# Architecture

This document explains how Telescope Lens is structured, how a request flows through the system, and how the pieces fit together.

> **Audience:** contributors, security reviewers, and anyone debugging the package.

---

## TL;DR

Telescope Lens is a **read-side** extension on top of Laravel Telescope.

- It **never writes** to `telescope_entries` (Telescope owns that table).
- It adds one column (`search_text`) and one optional table (`telescope_vectors`).
- All AI features (embeddings, vector search, LLM intent parsing) **degrade silently to SQL**. The package is fully usable with zero AI infrastructure.
- Two entry points: HTTP (`/telescope-sarto/*` for the SPA + API) and stdio JSON-RPC (`telescope-sarto:mcp-server` for AI assistants).

---

## High-level component map

```mermaid
flowchart LR
    subgraph Telescope["Laravel Telescope (existing)"]
        TS_DB[(telescope_entries<br/>telescope_entries_tags)]
        TS_AS[afterStoring hook]
    end

    subgraph Sarto["Telescope Lens"]
        direction TB
        Listener[TelescopeListener]
        Job[IndexBatchJob<br/>queued]
        SP[GeneratesSearchText trait]
        Emb[Embedder]
        VS{{VectorStore<br/>contract}}
        Qd[QdrantService]
        Pg[PgvectorService]

        SC[SearchController]
        EQ[EntryQueryService]
        EF[EntryFormatterService]
        QP[QueryProcessorService]
        BE[BatchExpander]
        LLM[LLMAdapter]

        MCP[McpServerCommand<br/>stdio JSON-RPC 2.0]

        SPA[Alpine.js SPA<br/>sarto-page.blade.php]
    end

    Browser((Browser)) -->|HTTP| SPA
    SPA -->|fetch /entries /search /sequence| SC
    AI((AI Assistant<br/>Claude/Cursor/Copilot)) -->|MCP stdio| MCP

    TS_AS --> Listener
    Listener --> Job
    Job --> SP
    Job --> Emb
    Job --> VS
    VS -. implements .- Qd
    VS -. implements .- Pg

    SC --> EQ
    SC --> EF
    SC --> QP
    SC --> Emb
    SC --> VS
    SC --> BE

    QP --> LLM

    EQ --> TS_DB
    Job --> TS_DB
    MCP --> SC
```

---

## The two read pipelines

### Track A — classic SQL (always available)

```
GET /telescope-sarto/entries?type=exception&user_id=42&time_range=24h
        │
        ▼
SearchController::entries()
        │
        ▼
EntryQueryService::buildQuery()  (whitelisted filters → parameter-bound SQL)
        │
        ▼
telescope_entries  (cursor pagination via min(sequence))
        │
        ▼
EntryFormatterService::formatEntry()  → JSON
```

No vector store, no LLM, no embedding service required. This is the safety net: if **anything** fails in Track B, the request silently falls back here.

### Track B — semantic AI search (opt-in)

```mermaid
sequenceDiagram
    participant U as Client
    participant C as SearchController
    participant Q as QueryProcessorService
    participant L as LLMAdapter
    participant E as Embedder
    participant V as VectorStore
    participant B as BatchExpander
    participant D as EntryQueryService
    participant DB as telescope_entries

    U->>C: GET /search?q="payment timeouts last hour"
    C->>Q: process(rawQuery)
    Q->>L: parse intent → JSON
    L-->>Q: {cleaned_query, filters, time_hint, exclude}
    Q-->>C: structured query

    C->>E: embed(cleaned_query)
    Note over E: 24h cache hit fast-path
    E-->>C: float[384]

    C->>V: search(vector, payload_filters, k)
    V-->>C: [uuid, ...]

    opt batch expansion enabled
        C->>B: expand(uuids)
        B-->>C: [uuid, ...]   (siblings of matched batches)
    end

    C->>D: fetchEntriesWithDetails(uuids, sql_filters)
    D->>DB: SELECT ... WHERE uuid IN (...)
    DB-->>D: rows
    D-->>C: formatted entries
    C-->>U: JSON response

    Note over C,DB: ANY exception above → fallbackSearch()<br/>SQL LIKE on search_text. Zero 5xx.
```

**Key invariants:**
- Embedding result cached 24 h keyed on input string — embedding API latency is the highest-cost step.
- Qdrant payload contains only `{uuid, type, batch_id, family_hash, created_at}` — no entry content (PII isolation).
- LLM is used **only** for query parsing — never for answer generation. This is *not* a RAG endpoint.
- `BatchExpander` caps siblings via `batch_expansion.max_siblings` (default 50) to keep `whereIn` lists bounded.

---

## Real-time ingestion

```mermaid
sequenceDiagram
    participant App as Laravel App
    participant T as Telescope
    participant L as TelescopeListener
    participant J as IndexBatchJob (queued)
    participant SP as GeneratesSearchText
    participant E as Embedder
    participant V as VectorStore

    App->>T: any watched event<br/>(query, request, exception, …)
    T->>T: store row in telescope_entries
    T->>L: afterStoring hook (sync)
    L->>L: try { dispatch(IndexBatchJob) }
    Note over L: catches everything,<br/>logs silently — never throws
    L-->>T: returns immediately

    Note over J: queue worker picks it up
    J->>SP: build search_text per type
    SP-->>J: clean searchable string
    J->>E: embed(text)
    E-->>J: float[384]
    J->>V: upsert(uuid, vector, payload)
    Note over J: idempotent via content_hash<br/>chunked in batches of 1000
```

**Why it's queued, not inline:** the listener fires inside the request lifecycle. Inline embedding HTTP calls would add 100–400 ms to every request. Queueing decouples response latency from AI latency.

---

## MCP pipeline (AI assistants)

```mermaid
flowchart LR
    AI((AI Assistant)) -- stdio JSON-RPC --> MCP[McpServerCommand]
    MCP --> Validate{whitelist filter<br/>+ uuid format<br/>+ limit caps}
    Validate -->|invalid| Error[reject silently]
    Validate -->|ok| Tools{dispatch tool}
    Tools --> SC[SearchController]
    SC --> EQ[EntryQueryService]
    SC --> Emb[Embedder]
    SC --> VS[VectorStore]
    EQ --> DB[(telescope_entries)]
    SC --> Out[format text or JSON<br/>cap mcp.max_response_chars]
    Out --> AI
```

The MCP server is a thin JSON-RPC bridge. It does **not** re-implement search; it calls the same `SearchController` methods used by the SPA, then formats the output for an LLM context window.

See [`MCP_USAGE.md`](MCP_USAGE.md) for the tool reference and prompt examples.

---

## Class diagram (read & ingest paths)

```mermaid
classDiagram
    class TelescopeSartoServiceProvider {
        +register()
        +boot()
        -bindVectorStore()
        -registerListener()
        -registerCommands()
    }

    class SearchController {
        -EntryQueryService queryService
        -EntryFormatterService formatterService
        +search(Request) JsonResponse
        +entries(Request) JsonResponse
        +show(uuid) JsonResponse
        +searchSimilar(Request) JsonResponse
        +batchTree(Request) JsonResponse
        +sequence(Request) JsonResponse
        +explainBatch(batchId) JsonResponse
        +types() JsonResponse
        +tags() JsonResponse
    }

    class EntryQueryService {
        -EntryFormatterService formatter
        +buildQuery(filters)
        +fetchEntriesWithDetails(uuids, filters)
        +fallbackSearch(rawQuery)
        +HIDDEN_ENTRY_TYPES
    }

    class EntryFormatterService {
        -methodMapCache
        +formatEntry(entry, includeBacktrace)
        +extractOrigin(entry, content)
        +extractExecutionInfo(entry)
        -lookupEnclosing(file, line)
        -buildSourceMap(file)
    }

    class QueryProcessorService {
        -LLMAdapter llm
        +process(rawQuery) ParsedQuery
    }

    class LLMAdapter {
        -driver
        -httpClient
        +chat(prompt)
    }

    class Embedder {
        -provider
        -apiKey
        +embed(text) array
    }

    class BatchExpander {
        +expand(uuids) array
    }

    class VectorStore {
        <<interface>>
        +upsert(points)
        +search(vector, filters, k)
        +delete(uuids)
        +ensureCollection()
        +stats()
    }

    class QdrantService {
        -host
        -port
        -apiKey
    }

    class PgvectorService {
        -connection
        -table
    }

    class TelescopeListener {
        +handleEntries(entries)
    }

    class IndexBatchJob {
        +handle(Embedder, VectorStore)
    }

    class GeneratesSearchText {
        <<trait>>
        +buildSearchText(entry)
    }

    class UsesTelescopeDatabase {
        <<trait>>
        +telescopeQuery(table)
    }

    SearchController --> EntryQueryService
    SearchController --> EntryFormatterService
    SearchController --> QueryProcessorService
    SearchController --> Embedder
    SearchController --> VectorStore
    SearchController --> BatchExpander
    SearchController ..> UsesTelescopeDatabase

    EntryQueryService --> EntryFormatterService
    EntryQueryService ..> UsesTelescopeDatabase

    QueryProcessorService --> LLMAdapter

    VectorStore <|.. QdrantService
    VectorStore <|.. PgvectorService

    TelescopeListener --> IndexBatchJob
    IndexBatchJob --> Embedder
    IndexBatchJob --> VectorStore
    IndexBatchJob ..> GeneratesSearchText

    TelescopeSartoServiceProvider ..> VectorStore
    TelescopeSartoServiceProvider ..> TelescopeListener
```

---

## Database touchpoints

| Object                        | Owned by   | Purpose                                                                |
| ----------------------------- | ---------- | ---------------------------------------------------------------------- |
| `telescope_entries`           | Telescope  | Source of truth. We **read only**.                                     |
| `telescope_entries_tags`      | Telescope  | Read only.                                                             |
| `telescope_entries.search_text` | Sarto    | Added column. Populated by listener. SQL `LIKE` target.                |
| `telescope_vectors`           | Sarto      | pgvector backing table (only when `TELESCOPE_VECTOR_STORE=pgvector`).  |
| Qdrant collection `telescope_entries` | Sarto | External vector index (only when `TELESCOPE_VECTOR_STORE=qdrant`). |

All Sarto SQL goes through the `UsesTelescopeDatabase` trait → uses the connection from `telescope.storage.database.connection`. Never `DB::table(...)` directly on Telescope tables.

---

## Entry classification

```
Primary entry types  (top-level visible)
  request, exception, job, command, mail, notification,
  schedule, event, client_request

Secondary / hidden  (only inside batch / sequence views)
  query, log, gate, model, cache, redis, view, dump
```

`EntryQueryService::HIDDEN_ENTRY_TYPES` enforces this. These types **never appear** at the top level of `/entries` or `/search`.

---

## Failure semantics — what falls back to what

| Failure                                | Behaviour                                                          |
| -------------------------------------- | ------------------------------------------------------------------ |
| Vector store unreachable               | Semantic endpoints return empty; SQL endpoints unaffected.         |
| Embedding provider unreachable         | `/search` falls back to `EntryQueryService::fallbackSearch()`.     |
| LLM parse fails / non-JSON             | Use raw query as-is, empty filters; continue to embedding step.    |
| `IndexBatchJob` throws                 | Logged, request not impacted (job lives on the queue).             |
| `TelescopeListener` throws             | Caught + logged silently — Telescope's own `afterStoring` chain is preserved. |

This is the package's central design promise: **no AI failure surfaces as a 5xx**.

---

## Security boundaries

- **Auth gate:** every Sarto route is wrapped by `AuthorizeTelescopeSarto` → `viewTelescopeSarto` Gate. Production denies by default unless email is in `allowed_emails`.
- **Recording loop guard:** `IgnoreTelescopeRecording` middleware brackets every Sarto route with `Telescope::stopRecording()` / `startRecording()` so the SPA's own queries don't pollute the dashboard.
- **Filter whitelist:** LLM-parsed filters are *re-validated* against a hardcoded whitelist before reaching `EntryQueryService::buildFilters()`. An LLM returning `{"connection": "..."}` is rejected silently.
- **MCP input validation:** `limit`, `type`, `uuid` are validated before any DB call.
- **Vector payload:** Qdrant points contain `{uuid, type, batch_id, family_hash, created_at}` only. No entry content reaches the vector store.
- **Rate limiting:** `/search` is rate-limited (configurable). `/entries` is not (cheap SQL).
- **Secrets:** API keys read from `config()` only. Never logged, never returned in JSON, never echoed in exceptions.

---

## Performance contracts

- Cursor pagination on `telescope_entries` only — `OFFSET` is forbidden (full-table scan at scale).
- `whereIn(uuid)` after vector search is bounded by `batch_expansion.max_siblings` (default 50).
- Embedding cache TTL: 24 h.
- Vector store upserts chunk size: 1000.
- LLM intent parsing uses cheap models (`gpt-4o-mini`, `claude-3-haiku`, `gemini-1.5-flash`). No retries on parse failure — fall back instead.

---

## Extension points

| Goal                                        | Touch here                                                       |
| ------------------------------------------- | ---------------------------------------------------------------- |
| Add / change per-type embedding text        | `src/Traits/GeneratesSearchText.php`                             |
| Add a search/filter parameter               | `src/Services/EntryQueryService::buildFilters()`                 |
| Add an LLM provider                         | `src/Services/LLMAdapter.php`                                    |
| Add an embedding provider                   | `src/Services/Embedder.php`                                      |
| Add a vector store backend                  | Implement `src/Contracts/VectorStore.php` (5 methods)            |
| Add an Artisan command                      | `src/Commands/` + register in `TelescopeSartoServiceProvider`    |
| Change API response shape                   | Must stay backward-compatible with `resources/views/sarto-page.blade.php` |

---

## Testing layout

- 131 tests / 419 assertions, runs in ~1.5 s.
- SQLite `:memory:` via Orchestra Testbench (`tests/TestCase.php`).
- All HTTP mocked via Mockery — zero network calls.
- Fluent fixtures: `tests/Fixtures/TelescopeEntryFactory.php`.

```bash
./vendor/bin/pest --no-coverage
```
