# Telescope Lens

> Error tracking, alerts and AI on top of Laravel Telescope — in your own database.

Telescope already records every exception, query and job in your application. Telescope
Lens turns that into something you can run a team on: exceptions grouped into **issues**,
**alerts** in Slack, Teams, Discord, PagerDuty, mail or a webhook when something breaks,
**AI root-cause analysis**, route performance, a dashboard with search and tracing, and
an **MCP server** so your AI coding assistant can read all of it.

No SaaS: it is a Composer package that keeps its data in your own database. Optionally,
run it on a second server as well, so it keeps working when your application cannot.

[![Packagist Version](https://img.shields.io/packagist/v/devsarto/telescope-lens)](https://packagist.org/packages/devsarto/telescope-lens)
[![Downloads](https://img.shields.io/packagist/dt/devsarto/telescope-lens)](https://packagist.org/packages/devsarto/telescope-lens/stats)
[![Tests](https://github.com/devsarto/telescope-lens/actions/workflows/tests.yml/badge.svg)](https://github.com/devsarto/telescope-lens/actions/workflows/tests.yml)
![Laravel](https://img.shields.io/badge/Laravel-11%20%7C%2012%20%7C%2013-red)
![PHP](https://img.shields.io/badge/PHP-%5E8.2-777BB4)
![License](https://img.shields.io/badge/license-MIT-blue)

![Issues: the production backlog with the last 24 hours at a glance](docs/screenshots/issues.png)

## Quick start

```bash
composer require devsarto/telescope-lens
php artisan telescope-lens:install --quick
```

Open `/telescope-lens`, throw an exception in your app, and it is there under **Issues**. No
account, no API key, no AI needed. For production, read [Going to production](#going-to-production) first.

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
  bulk actions, and a "Create GitHub issue / Jira ticket" button. Jira bugs can also open
  by themselves for issues above a level you choose (crashes and unhandled exceptions,
  every error, or everything), assigned to whoever you name.
- **Performance** (off by default) — requests and response-time charts, and p50 / p95 /
  p99, error rate and queries per request for every route; slow requests, slow queries
  and N+1 queries become issues. Pick a route to list its slowest, latest or failed
  requests, and open any of them on its timeline.
- **Overview** — the page Lens opens on. It lists only what needs attention: new and
  returning issues, failing jobs and tasks, failing or slow routes, failing outgoing hosts,
  and alerts that did not get through, each linked to the page with the rest.
- **Jobs** (with Performance) — every queued job's attempts, failures, retries, run time
  and queue wait (p50 / p95), sync jobs included. Failing jobs come first. Pick a job to
  list its latest attempts inline, each with how it ended and the issue it raised, and open
  any of them on its own timeline.
- **Releases, Outbound HTTP, Queries, Alerts** — the issues each release brought or brought
  back. Outgoing calls per host (failures, answer times; with Performance). Query patterns by
  time, count and N+1 (with Performance). Every alert Lens sent and whether it got through.
- **Scheduled tasks** — every task in your schedule watched: last run, duration,
  failures, runs that never started, and a strip of the last 50 runs.
- **AI root cause** — one click sends the stack and surrounding source (secrets masked)
  to your LLM provider and stores the diagnosis on the issue. Works with OpenAI,
  Anthropic, Gemini, Groq, OpenRouter, Hugging Face or a local Ollama.
- **Explore** — batch tree, waterfall timeline, N+1 and slow-query detection, keyword
  or natural-language search over everything Telescope recorded.
- **Custom spans** — time your own code with `TelescopeLens::span()`; the timeline shows
  it with the queries, HTTP calls and jobs that ran inside it nested underneath.
- **Failing test from an issue** — `telescope-lens:issues:test 42` (or the
  `write_failing_test` MCP tool) writes a Pest test that replays the recorded request or
  artisan command and lists the SQL it ran, so you know what to seed. It fails while the
  exception is still reported, and is marked incomplete where it needs you first (a
  signed-in user, a pruned occurrence). Also a **Write test** button on each issue. No AI
  involved; secrets are masked. The test needs Laravel 11.4+ (`Exceptions::fake()`).
- **MCP server** — Claude Code, Cursor, Copilot, Codex and others can list issues, read
  stack traces, follow a request's timeline and (once you allow it) mark issues resolved.
- **Keeps working when things break** — errors are kept on disk while the database is
  down; out-of-memory, time-limit and fatal errors are caught; an optional monitor server
  receives errors from your apps and tells you when one goes silent.
  See [`docs/RESILIENCE_AND_MONITOR.md`](docs/RESILIENCE_AND_MONITOR.md).
- **Works with no AI at all** — issues, alerts and keyword search need nothing but your
  database. Every AI feature is optional and fails soft.

### Screenshots

The demo app in this repository, with synthetic data from `lens:demo-seed` and one real request to
its `/demo/checkout` route. No customer data.

**Investigate an issue.** The request, the code at the throw site, the cause chain and tag breakdowns.

![Investigating an issue: the request, code at the throw site, the cause chain and tags](docs/screenshots/issue-investigation.png)

**Turn it into a failing test.** **Write test** replays the recorded request as a Pest test. No AI involved.

![A Pest test written from the recorded request, failing while the exception is still reported](docs/screenshots/failing-test.png)

**See which route is slow.** Requests, errors and p50 / p95 for one route, with every route ranked below.

![Requests, 5xx errors and p50/p95 response time for POST /checkout](docs/screenshots/performance.png)

---

## Install

Needs PHP 8.2+ and Laravel 11, 12 or 13 ([all requirements](#requirements)). Composer installs Laravel Telescope 5 if missing. Before the first production migration,
configure a separate database using the [storage and worker guide](docs/ISOLATED_STORAGE.md).
Existing installations keep their storage. Fresh local quick installs use a private
SQLite file. The original Telescope dashboard stays intact unless you opt into `--inject-ui`.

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
| Spike | An open issue reached 50 occurrences within the last hour (configurable) |

Rules route each kind of alert to different channels, add "users affected" and
"still unresolved after N hours" alerts, and a daily or weekly digest — see
[`docs/ISSUES_AND_ALERTS.md`](docs/ISSUES_AND_ALERTS.md#alerts).

To have serious issues open a Jira bug by themselves (production only, one per issue,
a comment when one comes back):

```dotenv
TELESCOPE_LENS_JIRA_URL=https://acme.atlassian.net
TELESCOPE_LENS_JIRA_EMAIL=bot@acme.com
TELESCOPE_LENS_JIRA_TOKEN=…
TELESCOPE_LENS_JIRA_PROJECT=OPS
TELESCOPE_LENS_JIRA_AUTO=high          # off | high | medium | all
TELESCOPE_LENS_JIRA_ASSIGNEE=          # Jira account ID; empty: the project's default
```

`high` is crashes, critical logs and unhandled exceptions; `medium` adds every other
error; `all` adds performance warnings. Every level is recorded and alerted either way.
See [levels](docs/ISSUES_AND_ALERTS.md#levels) and
[automatic tickets](docs/ISSUES_AND_ALERTS.md#opening-jira-bugs-by-themselves).

### Going to production

The dashboard routes are off in `production` until you set
`TELESCOPE_LENS_ROUTE_PRODUCTION=true`, and access goes through a gate. Say who may open it
in `config/telescope-lens.php`:

```php
'authorization' => [
    'gate'           => 'viewTelescopeLens',
    'allowed_emails' => ['you@company.com'],
],
```

With `allowed_emails` empty, your app's `viewTelescope` gate decides. With neither, nobody gets
in: the dashboard is open without a gate only in the `local` and `testing` environments, so a
staging server needs one of the two as well.

Run the scheduler
(the package schedules its own pruning, spool delivery and checks) and a real queue for
alerts. To keep tracking errors when the app or its database is down, add a monitor
server: [`docs/RESILIENCE_AND_MONITOR.md`](docs/RESILIENCE_AND_MONITOR.md).

📖 **[`docs/ISSUES_AND_ALERTS.md`](docs/ISSUES_AND_ALERTS.md)** — production checklist,
grouping rules, webhook payload and signature, custom channels, privacy, and what this
package does not do.

### Time your own code (spans)

Telescope records every query, but not what your code was doing between them. Wrap a
section in a span and the request's timeline in Explore shows it, with whatever ran inside
it nested underneath:

```php
use DevSarto\TelescopeLens\Span;
use DevSarto\TelescopeLens\TelescopeLens;

$total = TelescopeLens::span('pricing.calculate', fn () => $pricing->for($cart));

// With values to show alongside it (keep secrets out):
TelescopeLens::span('import.rows', function (Span $span) use ($rows) {
    $span->attribute('rows', count($rows));
    // ...
}, ['file' => $name]);

// Or around code you cannot wrap in a closure:
$span = TelescopeLens::startSpan('stripe.charge', ['order' => $order->id]);
// ...
$span->finish();
```

A span returns what its callback returns and rethrows what it throws, marked **failed** in
the timeline. Spans nest. They are stored as Telescope entries of type `span`, so your
Telescope filters apply to them and `telescope:prune` removes them with the rest; a span
never finished is not recorded. When Telescope is not recording, the code just runs.

### See how your queued jobs are doing

On **Jobs**, each job class has its attempts, how many failed for good or were retried
(released, timed out), its run time and its queue wait: from when it was queued, less its
delay, to its first attempt's start. Click a job: **Runs** lists each attempt of its latest
jobs, newest first, with how it ended, how long it ran and waited, and why it failed. Click
one to open that attempt on its timeline: the request or job that queued it, then what ran.
Tick **Failed for good only** to list the failures themselves, however many jobs ran since.
A job retried with `queue:retry` or from Horizon keeps its earlier attempts, and the retry is
numbered on from them. The numbers are recorded with Performance (`TELESCOPE_LENS_PERFORMANCE=true`), one
statement per attempt; every run is in Explore either way, listed as the job that ran.

### Find the slow requests behind a route

On **Performance**, click a route: below its charts, **Requests** lists the slowest, the
latest or the failed (5xx) requests Telescope still holds for it, with duration, queries,
memory and user. Click one to open it in Explore, on its timeline. Lens tags each request
Telescope records with its route (`route:GET /orders/{order}`) while performance recording
is on; requests recorded before that, or left out by Telescope's own filters, are not listed.

### Add AI (optional)

Nothing is chosen for you: the installer asks "Set up AI features now?" (default no),
and every provider list starts on "None". Add AI whenever you like:

```bash
php artisan telescope-lens:configure      # embedding provider, vector store, LLM
php artisan telescope-lens:sync-entries   # index existing entries for semantic search
```

There are two separate choices:

- **An LLM**, for root cause, explanations and natural-language queries: OpenAI, Anthropic,
  Gemini, Groq, Mistral, OpenRouter, Hugging Face, or Ollama on your own machine. Providers
  retire models: name another one with `OPENAI_LLM_MODEL`, `ANTHROPIC_LLM_MODEL`,
  `GEMINI_LLM_MODEL`, `GROQ_LLM_MODEL`, … when a built-in default stops working.
- **An embedding provider and a vector store** (`pgvector` or `qdrant`), for semantic search.
  This part is **experimental**. `telescope-lens:configure` creates the column or the collection
  for your model; after changing to a model with another dimension, run
  `php artisan telescope-lens:sync-entries --reindex`.

With no provider set, nothing is sent to an AI service. An `OPENAI_API_KEY` or `HF_TOKEN` that
your app keeps for its own use does not count as a choice: Telescope Lens uses a key only once
you name its provider in the settings below.

> **What is sent:** common shapes of secrets and personal data (passwords, tokens, API keys,
> e-mail addresses, card numbers) are masked in what goes to an LLM or an embedding provider.
> That is a safety net, not a guarantee. To keep all of it on your network, use Ollama.

---

## MCP — use Telescope from your AI CLI

```bash
php artisan telescope-lens:mcp-install
```

Auto-detects Claude Desktop, Claude Code, Cursor, Continue (VS Code / JetBrains), opencode, Copilot and Codex. Backs up existing config, merges in the Telescope Lens server.

The MCP server is read-only by default. To let your assistant resolve, ignore or reopen
issues, set `TELESCOPE_LENS_MCP_ALLOW_WRITES=true`.

Then in your AI CLI:

```
@telescope-lens what is broken right now? list the open issues
@telescope-lens show me issue 42 and the request that triggered it last
@telescope-lens I fixed the null check in PaymentService — mark issue 42 resolved   (needs ALLOW_WRITES=true)
@telescope-lens give me the latest failed jobs for user id 1, except auth requests
@telescope-lens slow queries last 6h hitting orders over 200ms
@telescope-lens explain batch 9c8e2-... — what went wrong?
@telescope-lens find batches semantically similar to 7af3...
```

### MCP tools

| Tool | What it does |
|---|---|
| `search_telescope_entries` | Keyword search combined with the filters below. The Swiss-army knife. |
| `get_telescope_entry` | Full detail of one entry by UUID. |
| `get_recent_exceptions` | Latest exceptions, filterable by class / user / time. |
| `list_entry_types` | Counts per entry type — discovery helper. |
| `get_batch` | Everything that happened in one request/job (by `batch_id`). |
| `get_sequence` | Full timeline with `delta_ms`, N+1 detection, slow flags, memory totals. By `batch_id` or a job's `job_uuid`; a queued job's run also names the job, its attempts, queue wait and what queued it. |
| `get_slow_queries` | Recent queries over a `min_ms` threshold, within a time range. |
| `find_similar_batches` | Semantic similarity over batches — finds recurring patterns. |
| `list_issues` | Open issues with counts, users affected and location. Filter by status / text. |
| `get_issue` | One issue: stack trace, code at the throw site, trend, recent occurrences. |
| `update_issue_status` | Resolve, ignore or reopen an issue. Off until `TELESCOPE_LENS_MCP_ALLOW_WRITES=true`. |
| `write_failing_test` | A Pest test that replays an issue's request or command and fails while its exception is reported. |

### Key filters (`search_telescope_entries`)

`type`, `time_range` (e.g. `1h`, `24h`, `7d`), `user_id`, `status`, `method`, `uri_contains`, `sql_contains`, `exception_class`, `level`, `slow`, `tag`, `limit` — all AND-combined, and always passed to SQL as bound parameters.

What the tools return is text your application recorded, and some of it came from your users
(URLs, input, exception messages). Treat it as untrusted: keep `TELESCOPE_LENS_MCP_ALLOW_WRITES`
off unless you need it, and review what your assistant proposes.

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
      "args": ["/absolute/path/to/your/laravel/app/artisan", "telescope-lens:mcp-server"]
    }
  }
}
```

📖 **Full guide:** [`docs/MCP_USAGE.md`](docs/MCP_USAGE.md) — all 12 tools, all 14 filters, power patterns, troubleshooting.

---

## Architecture (one diagram)

```mermaid
flowchart LR
    Browser((Browser)) --> SPA[Alpine SPA]
    AI((AI Assistant)) -- stdio JSON-RPC --> MCP[mcp-server]
    SPA --> SC[SearchController]
    MCP --> Tools[MCP tools<br/>one class per tool]
    Tools --> EQ
    SC --> EQ[EntryQueryService<br/>SQL filters]
    SC --> QP[QueryProcessor<br/>LLM intent]
    SC --> Emb[Embedder]
    SC --> VS{{VectorStore}}
    VS -. implements .- Qd[Qdrant]
    VS -. implements .- Pg[pgvector]
    EQ --> DB[(telescope_entries)]
    App[Exception handler<br/>shutdown handler] --> Cap[Capturer]
    Telescope[Telescope::afterStoring] --> Cap
    Cap --> T{{Transport}}
    T -- standalone / monitor --> Rec[IssueRecorder]
    T -- agent --> Mon[[Monitor server]]
    T -. database or monitor down .-> Spool[(Spool on disk)]
    Spool -. spool:flush .-> T
    Rec --> Issues[(telescope_lens_issues)]
    Rec --> Alerts[AlertDispatcher + rules] --> Ch[Mail / Slack / Teams / Discord / PagerDuty / Webhook]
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
| `telescope-lens:install [--quick] [--storage=…] [--prepare-only]` | Interactive (or non-interactive) install |
| `telescope-lens:configure [--embedding\|--llm\|--vector-store]` | Reconfigure providers |
| `telescope-lens:status [--strict]` | Config, connectivity, issue counts, alert channels |
| `telescope-lens:issues [--status=] [--resolve=ID] [--json]` | List issues or change their status |
| `telescope-lens:issues:backfill [--hours=N]` | Group exceptions Telescope already holds |
| `telescope-lens:issues:prune` | Delete old resolved / ignored issues |
| `telescope-lens:issues:test ID` | Print a failing Pest test that replays the issue |
| `telescope-lens:alerts:test [--channel=]` | Send a sample alert to each configured channel |
| `telescope-lens:alerts:evaluate` | Escalations, date snoozes, missed scheduled tasks (scheduled every 5 min) |
| `telescope-lens:alerts:digest [--period=weekly] [--dry-run]` | Send or preview the digest |
| `telescope-lens:sync-entries [--fresh] [--reindex] [--limit=N] [--type=...]` | Backfill / re-embed |
| `telescope-lens:prune [--keep=N] [--before="..."]` | Trim vectors |
| `telescope-lens:mcp-server [--health-check]` | JSON-RPC stdio server for AI CLIs |
| `telescope-lens:mcp-install [--client=...] [--print]` | Auto-wire the MCP into your CLIs |
| `telescope-lens:tickets:reconcile [id]` | Review uncertain ticket deliveries after checking the tracker |
| `telescope-lens:release [version]` | Mark a deploy, so issues can be read per release |
| `telescope-lens:spool:flush [--limit=N]` | Deliver errors kept on disk (scheduled every minute) |
| `telescope-lens:heartbeat` | Agent mode: tell the monitor this app is alive (scheduled every minute) |
| `telescope-lens:monitor:check` | Monitor mode: mark apps silent / up, check health URLs (scheduled every minute) |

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
| `GET` | `/sequence` | Timeline of a batch, in running order: `delta_ms`, `duration_own_ms`, `memory_kb`, `traceparent`, and for entries inside a span `span_uuid` and `depth`. For a queued job's worker batch (recognised from the batch alone; `dispatch_batch_id` optional): `job` (attempt, attempts, `queue_wait_ms`, duration) and `parent_jobs`, led by the request, command or schedule that started it |
| `GET` | `/batches/{batchId}/explain` | N+1, slow queries, memory peak, severity |
| `GET` | `/types` | Entry-type counts |
| `GET` | `/tags` | Tag counts |
| `GET` | `/issues` | Issues — `status`, `q`, `sort`, `level`, `type`, `environment`, `app`, `assignee`, `tag`, `page`; with counts per filter choice (`facets`) |
| `GET` | `/issues/overview` | The last 24 hours: occurrences, new, regressed, open by level, loudest issues |
| `GET` | `/issues/{id}` | One issue with trend, snapshot and recent occurrences |
| `POST` | `/issues/{id}/status` | `{"status": "resolved" \| "ignored" \| "unresolved"}` |
| `POST` | `/issues/{id}/assign` | `{"assignee": "jane@acme.com"}` (empty to unassign) |
| `POST` | `/issues/{id}/comments` | `{"body": "…"}` |
| `POST` | `/issues/{id}/snooze` | Until a time, N more occurrences or N more affected users |
| `POST` | `/issues/{id}/merge` / `/unmerge` | Fold duplicates into this issue, or split one off |
| `POST` | `/issues/bulk` | Resolve, ignore, reopen or delete several issues |
| `DELETE` | `/issues/{id}` | Delete an issue |
| `POST` | `/issues/{id}/analyse` | AI root cause (cached on the issue; `?refresh=1` to regenerate) |
| `POST` | `/issues/{id}/ticket` | `{"target": "github" \| "jira"}` — create a ticket and link it |
| `GET` | `/performance` | Per-route p50 / p95 / p99 and scheduled tasks (with their last runs) — `hours`, `sort`, `environment` |
| `GET` | `/performance/series` | Requests, errors and p50 / p95 / p99 over time — `hours`, `method`, `route` |
| `GET` | `/performance/requests` | The requests behind one route — `method`, `route` (the pattern, e.g. `/orders/{order}`), `hours`, `order` (`slowest` \| `recent` \| `errors`), `limit` (≤ 100) |
| `GET` | `/releases` | Releases with their new issues and regressions |
| `GET` | `/releases/issues` | The issues first seen in a release (`new`) and those that came back in it (`regressed`) — `version` (required), `app`, `environment` |
| `GET` | `/overview` | What needs attention in a period, the latest release and a health line — `hours` |
| `GET` | `/badges` | Job classes with a failure and alert deliveries that failed, in the last 24 hours |
| `GET` | `/jobs` | Per job class (and connection and queue): attempts, failed, retried, run time and queue wait — `hours`, `sort` (default `attention`), `environment` |
| `GET` | `/jobs/runs` | A job class's latest attempts in the period, with outcome, times and issue — `name` (required), `hours`, `limit`, `connection`, `queue`, `outcome` (`failed`: only the attempts that failed for good) |
| `GET` | `/http` | Outgoing calls per host: calls, failed, 4xx, answer time p50 / p95 / slowest — `hours`, `sort` (default `failed`), `environment` |
| `GET` | `/queries` | The first 100 query patterns in the order asked for: total time, executions, per run, N+1, p95, call site, `family_hash`; `summary.patterns` is how many there are — `hours`, `sort` (default `total_ms`), `dir` (`asc`; default `desc`), `environment` |
| `GET` | `/alerts` | Alert history with per-channel counts — `hours` (default 168), `channel`, `delivered` (`0` or `1`) |
| `GET` | `/apps` | The mode, and on a monitor the applications reporting and their state |
| `POST` | `/batches/{batchId}/ai-explain` | AI explanation of one request or job |
| `POST` | `/api/v1/ingest/errors` | Browser errors from `@lensErrors` (public key + allowed origins) — see [`docs/INGEST_API.md`](docs/INGEST_API.md) |
| `POST` | `/ingest`, `/heartbeat` | Monitor mode only: where agents send errors and heartbeats (bearer token) — see [`docs/INGEST_API.md`](docs/INGEST_API.md) |

Changes (`POST` / `DELETE` on issues) and the AI calls (`analyse`, `ai-explain`) go through the `authorization.manage_gate` gate when one is set.

### Examples

```http
GET /telescope-lens/entries?type=exception&time_range=1h&limit=50
GET /telescope-lens/entries?type=query&slow=true&time_range=24h
GET /telescope-lens/search?q=payment+retries+timing+out+after+deploy
GET /telescope-lens/sequence?batch_id=<uuid>
GET /telescope-lens/performance/requests?method=GET&route=/orders/{order}&order=slowest&hours=24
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
TELESCOPE_LENS_ALERT_HISTORY_DAYS=30               # days the Alerts page keeps what was sent
TELESCOPE_LENS_RELEASE=                            # e.g. $(git rev-parse --short HEAD)
TELESCOPE_LENS_JIRA_AUTO=off                       # high | medium | all: open Jira bugs by themselves
TELESCOPE_LENS_JIRA_ASSIGNEE=                      # Jira account ID for those bugs

# ── Production ───────────────────────────────────────────────────────────────
TELESCOPE_LENS_ROUTE_PRODUCTION=true               # dashboard is off in production by default
TELESCOPE_LENS_QUEUE_CONNECTION=redis              # alerts and indexing; default: your app's queue

# ── Monitor server (optional) — see docs/RESILIENCE_AND_MONITOR.md ────────────
TELESCOPE_LENS_MODE=standalone                     # or agent (in the app), monitor (on the second server)
TELESCOPE_LENS_MONITOR_URL=                        # agent: https://monitor.example.com/telescope-lens
TELESCOPE_LENS_MONITOR_TOKEN=

# ── AI (optional) ────────────────────────────────────────────────────────────
TELESCOPE_VECTOR_STORE=pgvector                    # or qdrant
TELESCOPE_LENS_EMBEDDING_PROVIDER=ollama           # or openai, huggingface, mistral, jina, voyageai, cohere, custom, none
TELESCOPE_LENS_LLM_DRIVER=ollama                   # or openai, anthropic, openrouter, groq, gemini, mistral, huggingface, none
OPENAI_API_KEY=
# OPENAI_LLM_MODEL=…                               # another model than the default; the same for the other providers
ANTHROPIC_API_KEY=
# ANTHROPIC_LLM_MODEL=…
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
- Database down, or monitor unreachable: the error is kept on disk and delivered later.
  Out-of-memory, time-limit and fatal errors are caught by a shutdown handler.
  Details: [`docs/RESILIENCE_AND_MONITOR.md`](docs/RESILIENCE_AND_MONITOR.md).
- Standalone mode keeps issues local by default. Optional forwarding queues masked summaries. In agent mode the error is
  sent to the monitor after the response has gone out, with a 2-second limit and a circuit
  breaker. Alerts are delivered by a queued job; each channel is tried independently and
  retried up to three times on a real queue.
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
| Database | PostgreSQL, MySQL or SQLite (whatever Telescope uses). CI runs the test suite on all three. MariaDB should work but is not tested. |
| Guzzle | `^7` or `^8` |
| pgvector or Qdrant | Optional — for semantic search |
| LLM provider | Optional — for root cause, explanations and natural-language queries |
| Browser access | The dashboard page loads Alpine.js from jsDelivr and a font from Bunny Fonts, so a strict CSP or an offline network must allow both |

---

## Development

```bash
composer test      # Pest, SQLite in memory, all HTTP faked
composer serve     # demo app with Telescope at http://127.0.0.1:8000/telescope-lens
```

The demo app (`workbench/`) has routes that misbehave on purpose — `/demo/checkout/1`,
`/demo/inventory`, `/demo/report` (errors), `/demo/slow`, `/demo/posts` (slow and N+1),
`/demo/oom`, `/demo/timeout` (fatal) — and two scheduled tasks.

To see every screen full, fill the demo app with two weeks of made-up history: about 20
issues of every type and level in two apps and two environments, four releases, every
state (resolved, ignored, snoozed three ways, regressed, merged), assignees and comments,
a week of timings for 15 routes, and six scheduled tasks with their runs:

```bash
vendor/bin/testbench lens:demo-seed --fresh
```

This command exists in the demo app only; it is not part of the package.

---

## Documentation

- [`docs/ISSUES_AND_ALERTS.md`](docs/ISSUES_AND_ALERTS.md) — issues, alerts, rules, performance, scheduled tasks, privacy, limits
- [`docs/RESILIENCE_AND_MONITOR.md`](docs/RESILIENCE_AND_MONITOR.md) — what happens when the database, PHP or the server fails; setting up a monitor server
- [`docs/INGEST_API.md`](docs/INGEST_API.md) — the monitor's ingest API: authentication, event schema, responses, limits, retries
- [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md) — flow diagrams, class diagram, failure semantics, security boundaries
- [`docs/MCP_USAGE.md`](docs/MCP_USAGE.md) — MCP tool reference, prompt examples, power patterns
- [`docs/mcp/SETUP.md`](docs/mcp/SETUP.md) — manual MCP wiring per client
- [`docs/ISOLATED_STORAGE.md`](docs/ISOLATED_STORAGE.md) — keeping telemetry in its own database, and the workers it needs
- [`SECURITY.md`](SECURITY.md) — reporting a vulnerability, hardening checklist
- [`CHANGELOG.md`](CHANGELOG.md) — release notes

---

## License

[MIT](LICENSE)
