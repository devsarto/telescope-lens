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
   TELESCOPE_AI_ROUTE_PRODUCTION=true
   ```

   ```php
   // config/telescope-lens.php
   'authorization' => [
       'gate'           => 'viewTelescopeLens',
       'allowed_emails' => ['you@company.com'],
   ],
   ```

   With `allowed_emails` empty, the gate falls back to Telescope's own `viewTelescope`
   gate. Issue recording and alerts work whether or not the dashboard is reachable.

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
| **Spike** | An open issue reached `spike.threshold` occurrences in the current hour (default 50) | At most once per `throttle_minutes` (default 30) per issue |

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

`event` is `issue.new`, `issue.regression` or `issue.spike`. When a secret is set, the
raw body is signed. Verify it before trusting the request:

```php
$expected = 'sha256=' . hash_hmac('sha256', $request->getContent(), config('services.lens.secret'));

abort_unless(hash_equals($expected, (string) $request->header('X-Telescope-Lens-Signature')), 401);
```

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

## AI root cause and privacy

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
| `telescope-lens:issues:prune [--resolved-days=N] [--stats-days=N]` | Delete old resolved / ignored issues and old trend rows |
| `telescope-lens:alerts:test [--channel=slack]` | Send a sample alert to each configured channel |
| `telescope-lens:status` | Issue counts, alert channels, release, queue and provider health |

`issues:backfill` fills in history on a first install and catches up after a gap at the
end. It skips exceptions older than an issue's latest recorded occurrence, so it does
not fill a gap in the middle of an issue's history.

---

## What this is not

Worth knowing before you rely on it:

- **It runs inside your application.** If the app cannot boot, or its database is down,
  nothing is recorded and no alert is sent. Keep an external uptime check.
- **It sees what Telescope records.** Exceptions that are caught and never reported,
  fatal errors that kill the process before Telescope stores its entries, and
  JavaScript errors in the browser are not captured.
- **Telescope has a cost in production.** It writes to your database on every recorded
  request. Keep its production filter narrow and prune daily.
- **Counts are per environment and per database.** There is no cross-project view.
- **No performance monitoring yet.** There are no p95 / throughput rollups; the
  per-request performance panel in Explore works on individual batches.
