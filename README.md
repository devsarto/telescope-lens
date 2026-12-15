# Telescope Lens

> Error tracking, alerts and AI on top of Laravel Telescope — in your own database.

Telescope already records every exception, query and job in your application. Telescope
Lens turns that stream into something you can run a team on: exceptions grouped into
**issues**, **mail and Slack alerts** when something new breaks, **AI root-cause
analysis**, a faster dashboard with search and tracing, and an **MCP server** so your AI
coding assistant can read all of it.

No SaaS, no agent, no extra service: it is a Composer package and four tables.

[![Packagist Version](https://img.shields.io/packagist/v/devsarto/telescope-lens)](https://packagist.org/packages/devsarto/telescope-lens)
[![Downloads](https://img.shields.io/packagist/dt/devsarto/telescope-lens)](https://packagist.org/packages/devsarto/telescope-lens/stats)
[![Tests](https://github.com/devsarto/telescope-lens/actions/workflows/tests.yml/badge.svg)](https://github.com/devsarto/telescope-lens/actions/workflows/tests.yml)
![Laravel](https://img.shields.io/badge/Laravel-11%20%7C%2012%20%7C%2013-red)
![PHP](https://img.shields.io/badge/PHP-%5E8.2-777BB4)
![License](https://img.shields.io/badge/license-MIT-blue)

![Issues view](docs/screenshots/issues.png)

---

## What you get

- **Issues** — exceptions grouped by root cause (exception class + the application code
  that threw it), with occurrence counts, users affected, first / last seen, release,
  an hourly trend and the stack trace with the code around the throw site. Issues are
  kept after `telescope:prune`.
- **Resolve, ignore, regressions** — resolve an issue and it reopens by itself, flagged
  as a regression, if it ever happens again.
- **Alerts** — mail, Slack, Microsoft Teams, Discord, PagerDuty and signed webhooks, for
  new issues, regressions, spikes, affected users and issues left open too long. Rules
  route each kind to the right people; a daily or weekly digest; per-issue throttling and
  an hourly cap.
- **Workflow** — assign, comment, snooze, merge duplicates, resolve in the next release,
  bulk actions, and a "Create GitHub issue / Jira ticket" button.
- **Performance** (off by default) — p50 / p95 / p99, error rate and queries per request
  for every route; slow requests, slow queries and N+1 queries become issues.
- **Scheduled tasks** — every task in your schedule watched: last run, duration,
  failures, and runs that never started.
- **AI root cause** — one click sends the stack and surrounding source (secrets masked)
  to your LLM provider and stores the diagnosis on the issue. Works with OpenAI,
  Anthropic, Gemini, Groq, OpenRouter, Hugging Face or a local Ollama.
- **Explore** — batch tree, waterfall timeline, N+1 and slow-query detection, keyword
  or natural-language search over everything Telescope recorded.
- **MCP server** — Claude Code, Cursor, Copilot and others can list issues, read stack
  traces, follow a request's timeline and mark issues resolved.
- **Works with no AI at all** — issues, alerts and keyword search need nothing but your
  database. Every AI feature is optional and fails soft.

![Issue detail, dark mode](docs/screenshots/issue-detail-dark.png)

---

## Install

```bash
composer require devsarto/telescope-lens
php artisan telescope-lens:install            # a few questions; AI is off unless you turn it on
php artisan telescope-lens:install --quick    # no questions: config, migrations, no AI
```

Package page: [packagist.org/packages/devsarto/telescope-lens](https://packagist.org/packages/devsarto/telescope-lens).

Open `/telescope-lens`. Exceptions that Telescope records from now on show up under
**Issues**. To group the ones it already holds:

```bash
php artisan telescope-lens:issues:backfill
```

### Get alerted

```dotenv
TELESCOPE_LENS_ALERT_MAIL_TO=oncall@company.com,backend@company.com
TELESCOPE_LENS_ALERT_SLACK_WEBHOOK=https://hooks.slack.com/services/XXX/YYY/ZZZ
```

```bash
php artisan telescope-lens:alerts:test
```

| Alert | When |
|---|---|
| New issue | First time an exception with this fingerprint is seen — once per issue |
| Regression | An issue you resolved happened again |
| Spike | An open issue passed 50 occurrences in the current hour (configurable) |

### Going to production

The dashboard routes are off in `production` until you set
`TELESCOPE_AI_ROUTE_PRODUCTION=true`, and access goes through a gate. Use a real queue
for alerts and indexing, and schedule pruning.

📖 **[`docs/ISSUES_AND_ALERTS.md`](docs/ISSUES_AND_ALERTS.md)** — production checklist,
grouping rules, webhook payload and signature, custom channels, privacy, and what this
package does not do.

### Add AI (optional)

Nothing is chosen for you: the installer asks "Set up AI features now?" (default no),
and every provider list starts on "None". Add AI whenever you like:

```bash
php artisan telescope-lens:configure      # embedding provider, vector store, LLM
php artisan telescope-lens:sync-entries   # index existing entries for semantic search
```

Embeddings go to `pgvector` (Postgres) or `qdrant`; providers are Ollama, OpenAI,
Anthropic, Gemini, Groq, Mistral, OpenRouter, Hugging Face and others. With no provider
set, nothing is ever sent anywhere.

> **Nothing leaves your network:** pick `pgvector` + `ollama`.

---

## MCP — use Telescope from your AI CLI

```bash
php artisan telescope-lens:mcp-install
```

Auto-detects Claude Desktop, Claude Code, Cursor, Continue (VS Code / JetBrains), opencode and Copilot. Backs up existing config, merges in the Telescope Lens server.

Then in your AI CLI:

```
@telescope-lens what is broken right now? list the open issues
@telescope-lens show me issue 42 and the request that triggered it last
@telescope-lens I fixed the null check in PaymentService — mark issue 42 resolved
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
| `list_issues` | Open issues with counts, users affected and location. Filter by status / text. |
| `get_issue` | One issue: stack trace, code at the throw site, trend, recent occurrences. |
| `update_issue_status` | Resolve, ignore or reopen an issue. Disable with `TELESCOPE_LENS_MCP_ALLOW_WRITES=false`. |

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

📖 **Full guide:** [`docs/MCP_USAGE.md`](docs/MCP_USAGE.md) — all 11 tools, all 14 filters, power patterns, troubleshooting.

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
    Telescope[Telescope::afterStoring] --> Rec[IssueRecorder]
    Rec --> Issues[(telescope_lens_issues)]
    Rec --> Alerts[AlertDispatcher] --> Ch[Mail / Slack / Webhook]
    SPA --> IC[IssueController] --> Issues
    MCP --> Issues
    Telescope --> Listener
    Listener --> Job[IndexBatchJob]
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
| `telescope-lens:status` | Config, connectivity, issue counts, alert channels |
| `telescope-lens:issues [--status=] [--resolve=ID] [--json]` | List issues or change their status |
| `telescope-lens:issues:backfill [--hours=N]` | Group exceptions Telescope already holds |
| `telescope-lens:issues:prune` | Delete old resolved / ignored issues |
| `telescope-lens:alerts:test [--channel=]` | Send a sample alert to each configured channel |
| `telescope-lens:alerts:evaluate` | Escalations, date snoozes, missed scheduled tasks (scheduled every 5 min) |
| `telescope-lens:alerts:digest [--period=weekly] [--dry-run]` | Send or preview the digest |
| `telescope-lens:sync-entries [--fresh] [--reindex] [--limit=N] [--type=...]` | Backfill / re-embed |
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
| `GET` | `/issues` | Issues — `status`, `q`, `sort`, `page`, `per_page` |
| `GET` | `/issues/{id}` | One issue with trend, snapshot and recent occurrences |
| `POST` | `/issues/{id}/status` | `{"status": "resolved" \| "ignored" \| "unresolved"}` |
| `POST` | `/issues/{id}/analyse` | AI root cause (cached on the issue; `?refresh=1` to regenerate) |
| `POST` | `/issues/{id}/ticket` | `{"target": "github" \| "jira"}` — create a ticket and link it |
| `GET` | `/performance` | Per-route p50 / p95 / p99 and scheduled tasks — `hours`, `sort`, `environment` |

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
# ── Issues and alerts — no AI needed ─────────────────────────────────────────
TELESCOPE_LENS_ALERT_MAIL_TO=oncall@company.com
TELESCOPE_LENS_ALERT_SLACK_WEBHOOK=https://hooks.slack.com/services/XXX/YYY/ZZZ
TELESCOPE_LENS_ALERT_WEBHOOK_URL=                  # optional, signed JSON POST
TELESCOPE_LENS_ALERT_WEBHOOK_SECRET=
TELESCOPE_LENS_ALERT_SPIKE_THRESHOLD=50            # occurrences per hour; 0 disables
TELESCOPE_LENS_RELEASE=                            # e.g. $(git rev-parse --short HEAD)

# ── Production ───────────────────────────────────────────────────────────────
TELESCOPE_AI_ROUTE_PRODUCTION=true                 # dashboard is off in production by default
TELESCOPE_LENS_QUEUE_CONNECTION=redis              # search indexing; default is sync

# ── AI (optional) ────────────────────────────────────────────────────────────
TELESCOPE_VECTOR_STORE=pgvector                    # or qdrant
TELESCOPE_AI_EMBEDDING_PROVIDER=ollama             # or openai, huggingface, mistral, jina, voyageai, cohere, custom, none
TELESCOPE_AI_LLM_DRIVER=ollama                     # or openai, anthropic, openrouter, groq, gemini, mistral, huggingface, none
OPENAI_API_KEY=
ANTHROPIC_API_KEY=
HF_TOKEN=
QDRANT_URL=http://localhost:6333
QDRANT_API_KEY=

# ── Privacy ──────────────────────────────────────────────────────────────────
TELESCOPE_LENS_LLM_ANALYSIS=true                   # false: never send telemetry to an LLM
TELESCOPE_LENS_SEND_SOURCE=true                    # false: keep source code out of AI root cause
```

Full reference: [`config/telescope-lens.php`](config/telescope-lens.php).

---

## Reliability

- Recording an issue or raising an alert never throws into your application; failures
  are logged with a `telescope-lens:` prefix.
- Recording issues makes no network call. Alerts are delivered by a queued job; each
  channel is tried independently and retried up to three times on a real queue.
- With no embedding provider configured, nothing is embedded: only the keyword search
  text is written. After three consecutive embedding failures, embedding pauses for five
  minutes instead of adding a timeout to every request.
- Vector store down → semantic endpoints return empty; SQL endpoints are unaffected.
- LLM parse fails → fallback to SQL `LIKE`; no 5xx.
- A failed embedding is retried: `sync-entries` picks up anything not yet embedded, and
  `--fresh` / `--reindex` force a full re-embed.

---

## Requirements

| Component | Version |
|---|---|
| PHP | `^8.2` |
| Laravel | `11 / 12 / 13` |
| Laravel Telescope | `^5` |
| Database | PostgreSQL, SQLite or MySQL / MariaDB (whatever Telescope uses). CI runs the test suite on SQLite, PostgreSQL and MySQL. |
| Guzzle | `^7` or `^8` |
| pgvector or Qdrant | Optional — for semantic search |
| LLM provider | Optional — for natural-language query parsing |

---

## Development

```bash
composer test      # Pest, SQLite in memory, all HTTP faked
composer serve     # demo app with Telescope at http://127.0.0.1:8000/telescope-lens
```

The demo app (`workbench/`) has routes that throw on purpose — `/demo/checkout/1`,
`/demo/inventory`, `/demo/report` — so the Issues view and alerts have something to show.

---

## Documentation

- [`docs/ISSUES_AND_ALERTS.md`](docs/ISSUES_AND_ALERTS.md) — issues, alerts, production checklist, privacy, limits
- [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md) — flow diagrams, class diagram, failure semantics, security boundaries
- [`docs/MCP_USAGE.md`](docs/MCP_USAGE.md) — MCP tool reference, prompt examples, power patterns
- [`docs/mcp/SETUP.md`](docs/mcp/SETUP.md) — manual MCP wiring per client
- [`CHANGELOG.md`](CHANGELOG.md) — release notes

---

## License

[MIT](LICENSE)
