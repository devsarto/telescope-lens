# MCP Usage

> Use Telescope Lens from any MCP-compatible AI coding CLI:
> Claude Desktop, Claude Code, Cursor, Continue (VS Code / JetBrains),
> opencode, GitHub Copilot Chat, …

## One-liner setup

```bash
php artisan telescope-lens:mcp-install
```

The installer auto-detects the CLIs you already have, backs up their config, and merges in the Telescope Lens MCP server. Re-run any time to wire a new tool.

To preview the JSON without writing anything:

```bash
php artisan telescope-lens:mcp-install --print
```

To verify the runtime is healthy:

```bash
php artisan telescope-lens:mcp-server --health-check
```

---

## How to ask (natural language)

Type these directly in your AI CLI — the agent picks the right tool and fills the filters automatically.

### Incidents & errors

```
@telescope-lens give me the latest failed jobs for user id 1, except auth requests
@telescope-lens QueryException entries in the last 24h grouped by URI
@telescope-lens show me POST /api/checkout requests with 500 status this week
@telescope-lens recent exceptions for user_email=alice@example.com
```

### Performance investigations

```
@telescope-lens slow queries last 6h hitting the orders table over 200ms
@telescope-lens find requests over 2 seconds today for user 42
@telescope-lens explain batch 9c8e2-... — what went wrong and where is the bottleneck?
@telescope-lens get the timeline for batch 9f7a... and tell me where the N+1 is
```

### Pattern discovery

```
@telescope-lens find requests semantically similar to batch 7af3...
@telescope-lens am I seeing repeated N+1 patterns in the last hour?
@telescope-lens exception clusters in the last week
```

### Discovery / triage

```
@telescope-lens what entry types do we have and how many of each?
@telescope-lens show me the full detail of entry abc-123-...
```

---

## Available tools

The MCP server exposes 12 tools. Tool descriptions are written for the LLM, so it knows when to call which one.

| Tool                       | What it does                                                                |
| -------------------------- | --------------------------------------------------------------------------- |
| `search_telescope_entries` | Hybrid search (vector + SQL filters). The Swiss-army knife.                 |
| `get_telescope_entry`      | Full detail of one entry by UUID.                                           |
| `get_recent_exceptions`    | Latest exceptions, filterable by class / user / time.                       |
| `list_entry_types`         | Counts per entry type — discovery helper.                                   |
| `get_batch`                | Everything that happened in one request/job (by `batch_id`).                |
| `get_sequence`             | Same batch ordered with `delta_ms`, **N+1 detection**, slow flags, totals. For a queued job's run (its worker `batch_id`, or `job_uuid`): the job, its attempts and queue wait, and the request or jobs that queued it. |
| `get_slow_queries`         | Slowest queries with `min_ms` threshold + time range.                       |
| `find_similar_batches`     | Semantic similarity over batches — finds recurring patterns.                |
| `list_issues`              | Issues (grouped exceptions) with counts, users affected, status, location.  |
| `get_issue`                | One issue: stack trace, code at the throw site, trend, recent occurrences.  |
| `update_issue_status`      | Mark an issue `resolved`, `ignored` or `unresolved` (needs `ALLOW_WRITES`). |
| `write_failing_test`       | A Pest test that replays the issue's request or command; fails while its exception is reported. |

### Working with issues

Issues are the place to start when the question is "what is broken?". They are grouped
by root cause and kept after Telescope prunes its entries, so they cover a longer period
than `get_recent_exceptions`.

```
@telescope-lens list the open issues, most frequent first
@telescope-lens show issue 42, then get the sequence for its latest occurrence
@telescope-lens write a failing test for issue 42, save it under tests/Feature, then fix the bug
@telescope-lens the fix for issue 42 is deployed — mark it resolved
```

`write_failing_test` replays the latest occurrence Telescope still holds: the HTTP request
(method, URI, payload) or the artisan command, with the SQL it ran listed as comments. It
fakes Laravel's exception handler and asserts the issue's exception is no longer reported,
and that the request was not stopped by auth, CSRF or a missing row first. A request made
by a signed-in user is marked incomplete until the test signs someone in. Secrets pass
through the same masking as the LLM path. When Telescope has pruned the occurrence (or, on
a monitor, an agent recorded it), or the issue is not an exception, you get a marked
skeleton that says why. The tool returns source and writes no file. The same test is
on each issue's page in the dashboard (**Write test**). It needs Laravel 11.4 or later,
the first release with `Exceptions::fake()`.

`get_issue` returns a `batch_id` for each recent occurrence still held by Telescope; pass
it to `get_batch` or `get_sequence` to see the queries, logs and jobs of that request.

A resolved issue reopens by itself, and alerts as a regression, if the exception happens
again — so an assistant marking an issue resolved too early is self-correcting.

---

## Filter reference (`search_telescope_entries`)

The `query` string is just one input. Combine it with **any** of these filters for surgical precision:

| Filter            | Type      | Example values                                                                |
| ----------------- | --------- | ----------------------------------------------------------------------------- |
| `query`           | string    | "slow DB queries", "failed payments", "deploys today"                         |
| `type`            | string    | `exception`, `request`, `job`, `query`, `log`, `command`, `event`, `mail`, `notification`, `cache`, `dump`, `model`, `gate`, `redis`, `view` |
| `time_range`      | string    | `15m`, `1h`, `6h`, `24h`, `7d`, `30d`                                         |
| `user_id`         | integer   | `42`                                                                          |
| `user_email`      | string    | `alice@example.com`                                                           |
| `status`          | string    | `500`, `404`, `failed`, `pending`                                             |
| `method`          | string    | `GET`, `POST`, `PUT`, `PATCH`, `DELETE`                                       |
| `level`           | string    | `debug`, `info`, `notice`, `warning`, `error`, `critical`, `alert`, `emergency` |
| `slow`            | boolean   | `true` — only slow-flagged                                                    |
| `exception_class` | string    | `QueryException`, `ModelNotFoundException`                                    |
| `uri_contains`    | string    | `/api/users`, `/checkout`                                                     |
| `sql_contains`    | string    | `select * from orders`, `INSERT INTO`                                         |
| `tag`             | string    | any Telescope tag                                                             |
| `limit`           | integer   | default 20, capped at `mcp.max_results` (default 100)                         |
| `format`          | string    | `text` (default) or `json`                                                    |

Filters are AND-combined. The `query` string drives the vector match; filters are exact predicates applied on top.

---

## Power patterns

### 1. Anchor by `batch_id` for root-cause work

One batch = one request lifecycle. Once you have a `batch_id` from a search result, use `get_sequence` for the full timeline with `delta_ms`, `is_slow`, `is_n_plus_one`, `duplicate_count`, `peak_memory_kb`, `type_counts`. Everything you need for a post-mortem without opening the UI.

```
Use get_sequence with batch_id="9f7a-..." and identify the slowest 3 queries.
```

### 2. Find systemic issues with `find_similar_batches`

If one request fails, vector search finds the 5 most similar prior batches → you immediately see whether it's a one-off or a recurring pattern.

```
Use find_similar_batches with batch_id="9f7a-..." limit=10 — am I shipping a regression?
```

### 3. Combine semantic + structured filters

Vector match on the `query` string + exact filters on top is far more precise than either alone:

```
Use search_telescope_entries with query="checkout failures",
status=500, uri_contains=/checkout, time_range=24h.
```

### 4. Use `format: "json"` for post-processing

When you want the AI to group, count, or diff the results, ask for JSON:

```
Use search_telescope_entries with type=exception, time_range=24h, format=json,
then group by exception_class and show counts.
```

### 5. Start unfamiliar apps with `list_entry_types`

Gives the AI the entry-type vocabulary it needs to ask better follow-ups.

```
@telescope-lens list entry types so we know what telemetry exists.
```

---

## Manual snippet (any other client)

If your client isn't covered by `mcp-install`, drop this into its config:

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

---

## Limits & guardrails

| Setting                            | Default | Purpose                                            |
| ---------------------------------- | ------- | -------------------------------------------------- |
| `mcp.max_results`                  | 100     | Hard cap on `limit` per tool call                  |
| `mcp.max_response_chars`           | 50000   | Total response cap — keeps your AI context safe    |
| `rate_limit.search`                | 100/min | Rate limit for the underlying search endpoint      |
| `mcp.allow_writes`                 | false   | `true` allows `update_issue_status`                |

All filters are whitelist-validated and parameter-bound — you cannot smuggle SQL through prompt-injected arguments.

---

## What it can't do (intentional)

- Modify or delete Telescope entries. The only write is an issue's status (`update_issue_status`), and it is refused unless `TELESCOPE_LENS_MCP_ALLOW_WRITES=true`.
- Run arbitrary SQL — only the typed filter set above.
- Talk to your LLM — that's your CLI's job. The MCP only retrieves and formats.

---

## Troubleshooting

**The CLI says "no MCP tools registered" or "telescope-lens unknown".**
Run `php artisan telescope-lens:mcp-install --print` to confirm the JSON is correct, then make sure your CLI's config file actually contains it (the installer prints which file it wrote).

**Tools list works but every search returns empty.**
You probably haven't run `php artisan telescope-lens:sync-entries` yet. The vector store is empty until backfilled.

**`find_similar_batches` always returns nothing.**
That tool requires AI to be configured (vector store + embedding provider). With no AI, the rest of the tools still work.

**Health check passes but tools time out.**
Check `php artisan telescope-lens:status` — it shows config + connectivity + entry counts and pinpoints which dependency is unreachable.
