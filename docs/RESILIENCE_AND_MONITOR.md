# Resilience and the monitor server

An error tracker is most needed exactly when things are going wrong: the database is down,
PHP runs out of memory, the server dies. This page explains what Telescope Lens does in
each of those cases, and how to run it on a second server so it keeps working when your
application cannot.

- [What happens when…](#what-happens-when)
- [The spool](#the-spool)
- [Crashes PHP cannot catch](#crashes-php-cannot-catch)
- [Monitor mode: a second server](#monitor-mode-a-second-server)
- [Setting up a monitor](#setting-up-a-monitor)
- [What it does not survive](#what-it-does-not-survive)

---

## What happens when…

| Situation | Without a monitor (`standalone`) | With a monitor (`agent` + `monitor`) |
|---|---|---|
| The package itself fails | Logged; your response is unaffected | Same |
| Your database is down | The error is kept in the spool and recorded when the database is back | The error is sent to the monitor; the app's database is not involved |
| Out of memory, time limit, fatal error | Kept in the spool by the shutdown handler, recorded on the next healthy request or scheduler run | Same, then sent to the monitor |
| The monitor is down | — | Kept in the spool; delivered when the monitor is back. Inline delivery may wait for a timeout |
| The app, its server or its scheduler dies | Nothing can notice — keep an external uptime check | The monitor raises "app silent" after 5 minutes without a heartbeat |
| An AI provider is down | Keyword search instead; root cause reports it is unavailable | Same |
| A Slack / Teams / … webhook fails | The other channels still send; retried 3 times on a real queue | Same, sent by the monitor |

See [isolated storage](ISOLATED_STORAGE.md) to keep full local history and forward
masked summaries. Deferred delivery uses workers and scheduled replay.

## The spool

When an error cannot be recorded straight away, it is written as a small JSON file in
`storage/telescope-lens/spool/`. That needs only the local disk: no database, no network.

- Each file is written under a temporary name and renamed, so a half-written file is never read.
- Inline local recording also retries pending events. Scheduled replay runs every
  minute by `telescope-lens:spool:flush`, which the package adds to your scheduler.
- Every error carries an id; one already recorded is skipped, so a retry never counts twice.
- At most 5,000 files, kept up to 72 hours (`spool.max_files`, `spool.max_age_hours`).

```dotenv
TELESCOPE_LENS_SPOOL=true                 # default
TELESCOPE_LENS_SPOOL_PATH=                # default: storage/telescope-lens/spool
TELESCOPE_LENS_SCHEDULE_SPOOL=true        # run spool:flush every minute
```

## Crashes PHP cannot catch

Out of memory, the time limit and fatal errors stop PHP before Laravel's error handler
runs. Telescope never sees them. Telescope Lens registers a shutdown handler at boot and
holds back 256 KB of memory for it. When PHP dies, the handler releases that memory and
writes the error, with peak memory and the limits in force, to the spool. It touches no
database, because at that point nothing else can be trusted.

These become issues of level **fatal**: `PHP\OutOfMemoryError`, `PHP\TimeLimitExceeded`
and `PHP\FatalError`. Out-of-memory and time-limit errors are grouped by what was running
(the route or command), not by the line where the limit happened to run out.

```dotenv
TELESCOPE_LENS_CAPTURE_FATAL=true         # default
```

## Monitor mode: a second server

Run the same package twice:

- **In your application, as an agent.** It records nothing in the application's database.
  After the response has been sent, it posts each error to the monitor, waiting at most
  2 seconds. If the monitor does not answer, a circuit breaker stops trying for 60
  seconds and errors go to the spool; your users never wait on the monitor. Every minute
  the scheduler sends a heartbeat.
- **On a small separate Laravel install, as the monitor.** It has its own database. It
  receives errors at `POST /telescope-lens/ingest`, groups them into issues, sends the
  alerts and serves the dashboard. Each application has its own name and token; issues
  are labelled with the application and the list can be filtered by it.

The monitor runs `telescope-lens:monitor:check` every minute: an application with no
heartbeat for 5 minutes is marked **silent** and an alert goes out ("shop stopped
reporting"); the next heartbeat marks it **up** again. It can also call a health URL of
each application.

## Setting up a monitor

**1. The monitor** — a fresh Laravel app with its own database:

```bash
composer require devsarto/telescope-lens
php artisan telescope-lens:install --quick --storage=existing
```

```dotenv
TELESCOPE_LENS_MODE=monitor
# One entry per application: name and a token of 16+ characters (e.g. `openssl rand -hex 24`)
TELESCOPE_LENS_MONITOR_APPS="shop:9f2c…,billing:4ab1…"
TELESCOPE_LENS_SILENT_AFTER=5             # minutes without a heartbeat before "silent"

# Alerts are sent from here, so configure the channels here
TELESCOPE_LENS_ALERT_SLACK_WEBHOOK=https://hooks.slack.com/services/…
TELESCOPE_LENS_ROUTE_PRODUCTION=true        # the dashboard, behind the viewTelescope gate
```

Run its scheduler (`* * * * * php artisan schedule:run`) and a queue worker. Health URLs
go in `config/telescope-lens.php`:

```php
'apps' => [
    'shop' => ['token' => env('LENS_TOKEN_SHOP'), 'health_url' => 'https://shop.example.com/up'],
],
```

**2. Each application**:

```dotenv
TELESCOPE_LENS_MODE=agent
TELESCOPE_LENS_APP_NAME=shop
TELESCOPE_LENS_MONITOR_URL=https://monitor.example.com/telescope-lens
TELESCOPE_LENS_MONITOR_TOKEN=9f2c…
```

Its scheduler must run too: it sends the heartbeat and empties the spool. Telescope can
stay on, be filtered, or be turned off in production; independent issue capture still works. The Composer dependency remains required.

**3. Check it:**

```bash
php artisan telescope-lens:heartbeat      # on the app: "Heartbeat accepted by https://monitor…"
php artisan telescope-lens:monitor:check  # on the monitor: the app is listed as "up"
```

Use HTTPS for the monitor URL: errors carry request data, and the token is sent with
each request. Outside local and testing environments, HTTPS and certificate
verification are required. In agent mode and production, scrubbing of
secrets and e-mail addresses (`privacy.redact_stored`) is on by default and applied
before anything leaves the application.

## What it does not survive

- **The process is killed from outside.** The operating system's out-of-memory killer, a
  segfault, or php-fpm's `request_terminate_timeout` end PHP without running any shutdown
  code, so nothing is recorded. If the whole app goes quiet, the heartbeat still notices.
- **The disk is lost.** The spool is on local disk. On a server whose storage is wiped on
  each deploy, errors still waiting in the spool are lost. Each server has its own spool,
  emptied by its own scheduler.
- **Nobody watches the monitor.** If the monitor dies, agents keep errors for up to 72
  hours and deliver them when it returns, but nothing tells you it is down. Point a free
  uptime service at the monitor's `/up` URL.
- **Standalone, with a dead scheduler and no traffic.** Without a monitor, a spool is only
  emptied by the scheduler or a successful request.

## How this was checked

Besides the automated tests, each case above was run for real with the demo app:
a request that ran out of memory and one that hit the time limit (both recorded as fatal
issues after the spool was emptied); the database file removed while an error happened
(kept, then delivered); an agent and a monitor as two processes with separate databases
(errors delivered; the monitor stopped and started again, with the errors kept in the
meantime and delivered afterwards; heartbeats stopped, the app marked silent with an
alert mail, then up again).
