# Issues, alerts and running in production

Telescope records what happened. Telescope Lens turns the exceptions it records into
**issues** — one per root cause, with a count, the users affected, a status and a
history — and tells you about them by **mail, Slack or webhook**.

- [How it works](#how-it-works)
- [Production checklist](#production-checklist)
- [Issues](#issues)
- [Alerts](#alerts)
- [AI root cause and privacy](#ai-root-cause-and-privacy)
- [Commands](#commands)
- [What this is not](#what-this-is-not)

---

## How it works

```mermaid
flowchart LR
    App[Your app throws] --> T[Telescope records the exception]
    T -- afterStoring --> R[IssueRecorder]
    R --> I[(telescope_lens_issues<br/>+ events, users, hourly stats)]
    R --> D{AlertDispatcher<br/>new? regression? spike?}
    D -- queued job --> M[Mail]
    D -- queued job --> S[Slack]
    D -- queued job --> W[Webhook]
    D -- event --> E[IssueAlertRaised<br/>your own listener]
    I --> UI[Issues view]
    I --> MCP[MCP: list_issues / get_issue]
```

Recording an issue is a handful of indexed database writes on Telescope's own
connection. No network call happens while the request is being served: alerts go out
from a queued job, and AI analysis only runs when someone asks for it.

Issues live in their own tables, so they **survive `telescope:prune`**. A pruned
occurrence loses its "open batch" link; the issue keeps its count, trend, stack trace
and the code around the throw site.

---

## Production checklist

1. **Install and migrate**

   ```bash
   composer require devsarto/telescope-lens
   php artisan migrate
   ```

   The migrations create `telescope_lens_issues`, `telescope_lens_issue_events`,
   `telescope_lens_issue_users` and `telescope_lens_issue_stats` on the connection
   Telescope uses.

2. **Let Telescope record exceptions in production.** Lens sees only what Telescope
   stores. The filter in the `TelescopeServiceProvider` that Telescope publishes already
   keeps reportable exceptions, failed requests, failed jobs and scheduled tasks outside
   `local`; make sure `TELESCOPE_ENABLED` is not `false` there.

3. **Prune both.** Telescope's entries grow quickly; issues do not, but resolved ones
   are worth clearing eventually.

   ```php
   // routes/console.php
   Schedule::command('telescope:prune --hours=48')->daily();
   Schedule::command('telescope-lens:issues:prune')->daily();
   ```

4. **Open the dashboard to the right people.** The routes are off in `production`
   until you turn them on, and access goes through a gate:

   ```dotenv
   TELESCOPE_LENS_ROUTE_PRODUCTION=true
   ```

   ```php
   // config/telescope-lens.php
   'authorization' => [
       'gate'           => 'viewTelescopeLens',
       'allowed_emails' => ['you@company.com'],
   ],
   ```

   With `allowed_emails` empty, the gate falls back to Telescope's own `viewTelescope`
   gate, and with neither, nobody gets in outside `local`. Issue recording and alerts work whether or not the dashboard is reachable.

5. **Use a real queue.**

   ```dotenv
   TELESCOPE_LENS_QUEUE_CONNECTION=redis     # search indexing (default: sync)
   ```

   Alerts are dispatched on your application's default queue connection (override with
   `TELESCOPE_LENS_ALERT_QUEUE_CONNECTION`). On the `sync` driver they are delivered by
   the PHP process that served the failing request, after Telescope stores its entries
   — a slow mail server or Slack then ties up that worker.

6. **Configure at least one alert channel and test it.**

   ```dotenv
   TELESCOPE_LENS_ALERT_MAIL_TO=oncall@company.com,backend@company.com
   TELESCOPE_LENS_ALERT_SLACK_WEBHOOK=https://hooks.slack.com/services/XXX/YYY/ZZZ
   ```

   ```bash
   php artisan telescope-lens:alerts:test
   ```

7. **Tell it which release is running** (optional, used for "first seen in" /
   "last seen in"):

   ```bash
   TELESCOPE_LENS_RELEASE=$(git rev-parse --short HEAD)
   ```

   Without it, the short commit is read from `.git` when the directory exists.

8. **Bring in history** (optional): `php artisan telescope-lens:issues:backfill` groups
   the exceptions Telescope already holds. It sends no alerts.

`php artisan telescope-lens:status` shows the result of all of the above in one place.

---

## Issues

### Grouping

Two exceptions belong to the same issue when they have the same **exception class** and
were thrown through the same **application code** — the class and method of the top
three application frames of the stack trace. Line numbers and messages are not part of
the fingerprint, so `Order #1 failed` and `Order #2 failed` are one issue, and the issue
survives a refactor that moves the `throw` a few lines.

Issues are separate per environment.

To group differently, register a resolver in a service provider:

```php
use DevSarto\TelescopeLens\TelescopeLens;

TelescopeLens::fingerprintUsing(function (array $exception, string $default): ?string {
    // $exception is Telescope's exception content: class, message, file, line, trace…
    if ($exception['class'] === \App\Exceptions\UpstreamTimeout::class) {
        return 'upstream-timeout';          // every upstream timeout is one issue
    }

    return null;                            // keep the default
});
```

### Levels

Every issue has a level, taken from what happened. Nothing is dropped for being "only" an
error or a warning: every level is recorded, counted and alerted the same way. The level
decides how loud it looks, what the Level filter shows, and which issues may open a Jira
bug by themselves.

| Level | What gives it | Serious enough for automatic tickets at |
|---|---|---|
| `fatal` | PHP died: out of memory, time limit, fatal error | `high` |
| `emergency`, `alert`, `critical` | `Log::critical()` and louder | `high` |
| `error`, unhandled | An exception nobody caught (the user saw a 500, the job failed) | `high` |
| `error`, handled | An exception you `report()`ed, and `Log::error()` lines | `medium` |
| `warning` | Slow requests, slow queries, N+1 queries | `all` |

### Lifecycle

| Status | Meaning |
|---|---|
| `unresolved` | Needs attention. New issues start here. |
| `resolved` | You fixed it. If it happens again it reopens by itself, counts a **regression**, and alerts. |
| `ignored` | Expected noise. Still counted, never alerted, hidden from the open list. |

Change status in the dashboard, from the command line
(`telescope-lens:issues --resolve=42`), or from an AI assistant over MCP
(`update_issue_status`).

### Leaving exceptions out

```php
// config/telescope-lens.php
'issues' => [
    'ignore_exceptions' => [
        \Illuminate\Validation\ValidationException::class,
        \Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class,
    ],
],
```

Subclasses and implementations of a listed class or interface are ignored too.

### What is stored

Per issue: class, message, the first file and line in your own code (plus the real throw
site when that is inside the framework), what was running (`POST /checkout`, a job
class, an artisan command), counts, first / last seen and release, and a snapshot of the
latest occurrence — up to 30 stack frames, the code lines Telescope captured around the
throw site, and the request method, URI, status and controller action.

**The user is stored as an id only.** Names and e-mail addresses that Telescope records
are not copied into the issue tables.

Per issue, the last 50 occurrences are kept (`issues.max_events_per_issue`), plus one
row per hour for the trend chart.

---

## Alerts

| Alert | When | How often |
|---|---|---|
| **New issue** | An exception with a fingerprint never seen before in this environment | Once per issue |
| **Regression** | A resolved issue happened again | Every time it reopens |
| **Spike** | An open issue reached `spike.threshold` occurrences within the last hour (default 50) | At most once per `throttle_minutes` (default 30) per issue |

On top of that, `max_per_hour` (default 30) caps the total number of alerts across all
issues, so a bad deploy that creates two hundred new issues does not send two hundred
messages. When the cap is reached, one line is written to the log and further alerts for
that hour are dropped; the issues are still recorded.

Ignored issues never alert. Turn individual alert types off under `alerts.on`.

### Mail

```dotenv
TELESCOPE_LENS_ALERT_MAIL_TO=oncall@company.com,backend@company.com
TELESCOPE_LENS_ALERT_MAILER=ses        # optional; defaults to your default mailer
```

Uses your application's mail configuration and `from` address.

### Slack

Create an [incoming webhook](https://api.slack.com/messaging/webhooks) for the channel
and set:

```dotenv
TELESCOPE_LENS_ALERT_SLACK_WEBHOOK=https://hooks.slack.com/services/XXX/YYY/ZZZ
```

### Webhook

```dotenv
TELESCOPE_LENS_ALERT_WEBHOOK_URL=https://ops.company.com/hooks/telescope-lens
TELESCOPE_LENS_ALERT_WEBHOOK_SECRET=a-long-random-string
```

A `POST` with a JSON body:

```json
{
  "event": "issue.new",
  "reason": "new",
  "headline": "New issue",
  "app": "Shop",
  "environment": "production",
  "url": "https://shop.example.com/telescope-lens?view=issues&issue=42",
  "sent_at": "2026-12-15T09:30:00+00:00",
  "issue": {
    "id": 42,
    "status": "unresolved",
    "exception_class": "App\\Exceptions\\PaymentFailed",
    "short_class": "PaymentFailed",
    "message": "Card was declined",
    "culprit": "POST /checkout",
    "file": "app/Services/PaymentService.php",
    "line": 145,
    "occurrences": 1,
    "occurrences_this_hour": null,
    "users_affected": 1,
    "first_seen_at": "2026-12-15 09:30:00",
    "last_seen_at": "2026-12-15 09:30:00",
    "first_release": "a41c9e0",
    "last_release": "a41c9e0",
    "regressions": 0
  }
}
```

`event` is `issue.new`, `issue.regression`, `issue.spike`, `issue.users` or
`issue.unresolved_for`; alerts sent by a rule also carry `"rule": "<name>"`. When a secret
is set, the request carries

```
X-Telescope-Lens-Signature: t=1765791000,v1=<hex HMAC-SHA256 of "1765791000.<raw body>">
```

The timestamp is part of what is signed, so a captured request cannot be replayed later.
Verify it before trusting the request — the package ships the check:

```php
use DevSarto\TelescopeLens\Services\Alerts\AlertSender;

abort_unless(AlertSender::verifySignature(
    $request->getContent(),
    $request->header('X-Telescope-Lens-Signature'),
    config('services.lens.secret'),
    tolerance: 300,            // seconds; 0 skips the age check
), 401);
```

Without the package on the receiving side: split the header on `,`, recompute
`hash_hmac('sha256', $t . '.' . $body, $secret)`, compare with `hash_equals`, and refuse
timestamps more than a few minutes old.

### More channels: Teams, Discord, PagerDuty, more Slack rooms

Name as many destinations as you need under `alerts.channels`. The three settings above
are channels too, named `mail`, `slack` and `webhook`.

```php
'channels' => [
    'oncall'   => ['type' => 'pagerduty', 'routing_key' => env('PAGERDUTY_ROUTING_KEY')],
    'backend'  => ['type' => 'slack',     'webhook_url' => env('SLACK_BACKEND_WEBHOOK')],
    'teams'    => ['type' => 'teams',     'webhook_url' => env('TEAMS_WEBHOOK')],
    'discord'  => ['type' => 'discord',   'webhook_url' => env('DISCORD_WEBHOOK')],
    'leads'    => ['type' => 'mail',      'to' => 'cto@acme.com,lead@acme.com'],
    'billing'  => ['type' => 'webhook',   'url' => env('BILLING_HOOK'), 'secret' => env('BILLING_HOOK_SECRET')],
],
```

| Type | Sends |
|---|---|
| `teams` | An Adaptive Card to a Teams Workflows / incoming webhook URL |
| `discord` | One embed; `@everyone` in an exception message does not ping anyone |
| `pagerduty` | Events API v2 `trigger`. One incident per issue (`dedup_key`), so repeats update it. `severity` defaults to `critical` for fatal issues, `error` otherwise; set `'severity' => 'warning'` on the channel to override |

A channel whose destination is empty is left out, so an unset env variable switches it off.
`php artisan telescope-lens:alerts:test --channel=oncall` sends a sample to one channel.

### Rules: who hears about what

Without rules, new issues, regressions and spikes go to every channel. With
`alerts.rules`, each rule says when it fires, for which issues, and where it goes:

```php
'rules' => [
    ['name' => 'prod-new',  'when' => 'new', 'environment' => 'production', 'channels' => ['backend']],
    ['name' => 'payments',  'when' => 'new', 'class' => 'App\\Exceptions\\Payment*', 'channels' => ['oncall']],
    ['name' => 'acme',      'when' => 'new', 'tag' => ['tenant' => 'acme'], 'channels' => ['leads']],
    ['name' => 'busy',      'when' => 'spike', 'threshold' => 200, 'throttle_minutes' => 60],
    ['name' => 'wide',      'when' => 'users', 'threshold' => 25, 'channels' => ['oncall']],
    ['name' => 'escalate',  'when' => 'unresolved_for', 'hours' => 4, 'level' => 'fatal', 'channels' => ['oncall']],
    ['name' => 'dead-app',  'when' => 'app_silent', 'channels' => ['oncall']],
],
```

| `when` | Fires | How often |
|---|---|---|
| `new` | The first occurrence of an issue | Once per issue |
| `regression` | A resolved issue happened again (or a snooze ended) | Every time, or at most once per `throttle_minutes` |
| `spike` | `threshold` occurrences in the last hour (default `spike.threshold`) | Once per `throttle_minutes` (default 30) |
| `users` | `threshold` affected users | Once per issue |
| `unresolved_for` | Still unresolved `hours` after it opened or came back — escalation | Once per open spell |
| `app_silent` | Monitor mode: an application stopped sending heartbeats, failed its health check, or recovered | Each change |
| `cron` | A scheduled task failed, did not start when due, or recovered | Each change |

Filters, all optional and combined with AND: `environment`, `app`, `level`, `type`
(`exception`, `log`, `fatal`), `class` and `culprit` (with `*` wildcards), `handled`
(`true` / `false`), `tag` (`['tenant' => 'acme']`; a list of values matches any).
`channels` omitted means every channel. Each rule keeps its own cooldown per issue, so
"page on-call once" and "post to Slack every 30 minutes" do not interfere. `max_per_hour`
still caps the total.

`unresolved_for` and snoozes that end on a date are checked by
`telescope-lens:alerts:evaluate`, which the package adds to your scheduler every five
minutes (`TELESCOPE_LENS_SCHEDULE_ALERTS=false` to stop that).

### Digest

```dotenv
TELESCOPE_LENS_DIGEST=daily          # or weekly (Mondays)
TELESCOPE_LENS_DIGEST_AT=09:00
```

One message: occurrences, new issues, regressions, resolved, and the five loudest open
issues of the period. `alerts.digest.channels` limits where it goes. Preview it with
`php artisan telescope-lens:alerts:digest --dry-run`.

### Tickets in GitHub or Jira

With credentials set, each issue gets a **Create GitHub issue** / **Create Jira ticket**
button (`POST /issues/{id}/ticket`, `{"target": "github"}`). The ticket gets the message,
where it happens, counts and releases, and a link back; the issue keeps a link to the
ticket and a line in its history. Text is masked like alert text.

```dotenv
TELESCOPE_LENS_GITHUB_TOKEN=github_pat_…        # fine-grained, Issues: read and write
TELESCOPE_LENS_GITHUB_REPOSITORY=acme/shop

TELESCOPE_LENS_JIRA_URL=https://acme.atlassian.net
TELESCOPE_LENS_JIRA_EMAIL=bot@acme.com
TELESCOPE_LENS_JIRA_TOKEN=…                     # API token
TELESCOPE_LENS_JIRA_PROJECT=OPS
```

#### Opening Jira bugs by themselves

```dotenv
TELESCOPE_LENS_JIRA_AUTO=high                   # off (default) | high | medium | all — see Levels
TELESCOPE_LENS_JIRA_ASSIGNEE=5b10ac8d82e05b22cc7d4ef5   # Jira account ID; empty: the project's default
TELESCOPE_LENS_TICKET_AUTO_ENVIRONMENTS=production       # comma-separated, or * for any
TELESCOPE_LENS_TICKET_AUTO_MAX_PER_HOUR=10
```

With `TELESCOPE_LENS_JIRA_AUTO` set, a **new** issue at or above that level opens a bug
without anyone pressing the button. `high` means crashes, critical logs and unhandled
exceptions; `medium` adds handled exceptions and error logs; `all` adds performance
warnings.

- **One bug per issue.** Later occurrences only count. When a resolved issue comes back,
  the bug gets a comment ("came back after being resolved … now in v2.4.1") instead of a
  second bug. A snoozed issue waking up is not a return and adds nothing.
- Workers must share a cache with atomic locks and the same Telescope database. Migration
  `000008` records ticket deliveries there. Automatic jobs and rules share one comment
  per tracker and regression. Deleting an issue removes its delivery records.
- **Production only** unless `TELESCOPE_LENS_TICKET_AUTO_ENVIRONMENTS` lists more.
- **Who gets it:** if the issue is assigned in the dashboard to an e-mail address Jira
  knows, that person (turn off with `TELESCOPE_LENS_JIRA_ASSIGN_FROM_DASHBOARD=false`);
  otherwise `TELESCOPE_LENS_JIRA_ASSIGNEE`; otherwise whoever the project assigns by
  default. The manual button uses the same rule. To find an account ID, open the person's
  profile in Jira: it is the last part of the address.
- **At most 10 an hour** (`TELESCOPE_LENS_TICKET_AUTO_MAX_PER_HOUR`, 0 for no limit), so
  an incident with many new issues does not flood the board. Issues past the limit can
  still be ticketed from the button.
- Tickets are opened by a queued job on the alert queue. With a real queue (Redis,
  database…) the request never waits for Jira; on the `sync` queue it does, so use a real
  queue in production. Automatic jobs can retry twice, after 2 and 4 minutes.
  A confirmed rejection such as HTTP 429 allows a new request. If Jira rejects an
  assignee, Lens tries again without the assignment.

#### Recovering an uncertain tracker write

Lens records each attempt before sending it. If the tracker returns a ticket URL but
linking the issue fails, a retry reuses the saved URL. A timeout, server error, malformed
success response or interrupted worker can leave the outcome unknown. Replaying the job
will not send that request again until someone verifies the outcome.

Run `php artisan telescope-lens:tickets:reconcile` to list the first 100 pending
deliveries. Check the tracker, verify the worker has stopped and wait at least a minute
from the start of the attempt. Replace `42` with the **delivery ID** in the applicable command.

- If the ticket exists, run `php artisan telescope-lens:tickets:reconcile 42 --url=https://example.atlassian.net/browse/OPS-123`.
- If the regression comment exists, run `php artisan telescope-lens:tickets:reconcile 42 --commented`.
- Only if the tracker confirms the write is absent, run `php artisan telescope-lens:tickets:reconcile 42 --missing`.
  This clears the reservation so a later attempt can proceed. A queued retry may still be pending.

These commands update local records only. If no retry remains after clearing a missing
ticket, use the issue's Create ticket button.

#### Tickets from an alert rule

For finer control than one level setting, name a tracker as a channel and send issues to
it with a rule. Everything a rule can filter on (level, type, exception class, route or job,
handled, tag, environment, app, users affected, spikes) then decides what becomes a ticket:

```php
'channels' => [
    'jira' => ['type' => 'jira'],          // uses the TELESCOPE_LENS_JIRA_* credentials
],
'rules' => [
    // Payment errors that reach 20 affected users become a bug, whatever their level.
    ['name' => 'payments-to-jira', 'when' => 'users', 'threshold' => 20,
     'class' => 'App\\Exceptions\\Payment*', 'channels' => ['jira']],
],
```

A ticket channel only acts when a rule names it: alerts sent to "every channel" and
notices (scheduled tasks, silent apps, the digest) never open tickets. An issue that
already has a ticket gets a comment when it comes back after being resolved, and nothing
for other alerts.

`TELESCOPE_LENS_GITHUB_AUTO` and `TELESCOPE_LENS_GITHUB_ASSIGNEE` (a GitHub username) do
the same for GitHub Issues. If both are on, an issue gets one ticket, in Jira.

### Your own channel

`IssueAlertRaised` is fired for every alert that passes the rules above, whether or not
a built-in channel is configured:

```php
use DevSarto\TelescopeLens\Events\IssueAlertRaised;

Event::listen(function (IssueAlertRaised $event) {
    // $event->issueId, $event->reason ('new' | 'regression' | 'spike')
    PagerDuty::trigger(...);
});
```

The listener runs inside the request that recorded the exception — queue anything slow.

### Delivery and failures

Each channel is tried independently; one failing does not stop the others. On a real
queue a failed channel is retried up to three times. A delivery failure is logged
(`telescope-lens: slack alert failed …`) and never throws into your application.

---

## Performance

Off by default, because it adds work to every request:

```dotenv
TELESCOPE_LENS_PERFORMANCE=true
TELESCOPE_LENS_PERFORMANCE_SAMPLE=1.0     # 0.1 = time one request in ten
```

When it is on, each sampled request adds one row update to an hourly rollup per route
(`telescope_lens_perf`): requests, 5xx responses, total and slowest time, queries, and a
histogram of response times. The **Performance** tab reads it back as requests per minute,
error rate, p50 / p95 / p99, slowest and queries per request, for the last hour, day or
week, with two charts above the table: requests (5xx errors in red) and response time
(p95 and p50) over time. Click a route to chart it alone. The charts use one point per hour
(per three hours over a week), so the "1 hour" view still charts the last day. Percentiles are estimated from the histogram (buckets at 25, 50, 100, 200, 300, 500,
750 ms, 1, 1.5, 2, 3, 5, 8, 13, 20 s), so they are accurate to within a bucket. Requests
no route matched (random 404s) and the dashboard's own requests are not counted. Rows are
kept 14 days (`performance.retention_days`), pruned with the issues.

Whatever the sample rate, every request is also checked for three problems, each of
which becomes an issue of type `performance` (level `warning`):

| Issue | When | Grouped by |
|---|---|---|
| Slow request | The request took `TELESCOPE_LENS_SLOW_REQUEST_MS` (default 3000) or more | Route |
| Slow query | One query took `TELESCOPE_LENS_SLOW_QUERY_MS` (default 1000) or more | The query, without its values |
| N+1 query | The same `SELECT` ran `TELESCOPE_LENS_N_PLUS_ONE` (default 10) times or more in one request | Route and query |

Slow queries and N+1 issues point at the line in your code that ran the query. A slow
request carries the five most expensive queries. Set a threshold to `0` to switch that check off.

Performance issues do **not** alert by default. To be told:

```php
['name' => 'perf', 'when' => 'new', 'type' => 'performance', 'channels' => ['backend']],
```

In agent mode the issues are sent to the monitor like any other; the per-route rollup is
kept only in standalone and monitor installs.

## Scheduled tasks

On by default (`TELESCOPE_LENS_CRON=false` to stop it). Every task in your schedule is
tracked in `telescope_lens_cron`: last start, last finish, duration, exit code, error,
number of runs and failures in a row. The **Performance** tab lists them, with the last 50
runs of each as a strip of small bars: height is how long the run took, red is a failure.
Hover a bar for its time, duration and error. The runs are kept in
`telescope_lens_cron_runs` (migration `000007`). Migration `000008` tracks deliberate skips
and background runs. Laravel reports the task name on completion without a unique run
ID, so durations are unavailable for overlapping background executions. The next
non-overlapping run has a duration again once all completions arrive.

| State | Meaning |
|---|---|
| OK | The last run finished well |
| Failing | The last run threw or exited with a non-zero code |
| Did not run | It was due more than `TELESCOPE_LENS_CRON_GRACE` minutes ago (default 5) and has not started — usually `schedule:run` is not running on that server |

Each change of state sends one notice: failed, did not run, running normally again.
Route them with a `cron` rule (`['name' => 'ops', 'when' => 'cron', 'channels' => ['oncall']]`);
without one they go to every channel. Missed runs are checked by
`telescope-lens:alerts:evaluate` every five minutes — which needs the scheduler itself, so
a server whose scheduler is completely dead is caught by monitor mode's heartbeat instead.

---

## AI root cause and privacy

Stored issue masking defaults on for production and agents. Review
TELESCOPE_LENS_REDACT_STORED separately from AI masking. Native Telescope records
need their own capture filters. See [isolated storage](ISOLATED_STORAGE.md) for
queue, spool and monitor privacy boundaries.

The **AI root cause** button on an issue sends its exception, stack trace and a few
lines of source around the application frames to the LLM provider you configured, and
stores the answer on the issue. It runs only when someone clicks it (or regenerates it).

Before anything is sent, e-mail addresses, bearer tokens, API keys, JWTs, card numbers,
long hex secrets and `password=` / `token=` style values are masked.

```dotenv
TELESCOPE_LENS_LLM_ANALYSIS=false   # turn AI explain and AI root cause off entirely
TELESCOPE_LENS_SEND_SOURCE=false    # keep source code out of issue analysis
TELESCOPE_LENS_REDACT=true          # masking (on by default)
```

Add your own patterns under `privacy.redact_patterns`. Masking is pattern-based: it
catches the common shapes of secrets, not every possible one. If your telemetry must not
leave your infrastructure, use a local provider (Ollama) or set
`TELESCOPE_LENS_LLM_ANALYSIS=false`.

The answer is a model's reading of a stack trace. Check it against the code.

---

## Commands

| Command | Purpose |
|---|---|
| `telescope-lens:issues` | List issues. `--status=`, `--sort=`, `--search=`, `--limit=`, `--json` |
| `telescope-lens:issues --resolve=ID --ignore=ID --reopen=ID` | Change status (repeatable) |
| `telescope-lens:issues:backfill [--hours=N]` | Group exceptions Telescope already holds. No alerts. Safe to re-run |
| `telescope-lens:issues:test ID` | Print a Pest test that replays the issue's request or command and fails while the bug is there |
| `telescope-lens:issues:prune [--resolved-days=N] [--stats-days=N]` | Delete old resolved / ignored issues and old trend rows |
| `telescope-lens:alerts:test [--channel=slack]` | Send a sample alert to each configured channel |
| `telescope-lens:alerts:evaluate` | Escalation rules, date snoozes and missed scheduled tasks (scheduled every 5 minutes) |
| `telescope-lens:alerts:digest [--period=weekly] [--dry-run]` | Send (or print) the digest |
| `telescope-lens:status` | Issue counts, alert channels, release, queue and provider health |

`issues:backfill` fills in history on a first install and catches up after a gap at the
end. It skips exceptions older than an issue's latest recorded occurrence, so it does
not fill a gap in the middle of an issue's history.

---

## What this is not

Worth knowing before you rely on it:

- **Standalone, it runs inside your application.** While the database is down errors are
  kept on disk, but alerts wait until it is back, and if the app cannot boot at all
  nothing is recorded. A [monitor server](RESILIENCE_AND_MONITOR.md) removes that
  dependency and notices a silent app; without one, keep an external uptime check.
- **It sees what your application reports.** Exceptions that are caught and never
  reported, processes killed from outside (the OS out-of-memory killer, a segfault,
  php-fpm's hard timeout), and JavaScript errors in the browser are not captured.
- **Telescope has a cost in production.** It writes to your database on every recorded
  request. Keep its production filter narrow and prune daily.
- **Counts are per environment and per database.** A monitor server labels each
  application's issues and filters by it, but there are no combined dashboards.
- **Performance is basic.** Per-route timings and slow / N+1 detection, from the server's
  side only: no distributed tracing across services, no profiling, no browser timings.
