# Isolated Telescope storage

Composer installs Laravel Telescope 5 as a required dependency. Keep discovery and
the native database driver enabled. Telescope and Lens share one SQL schema. The
native dashboard, tag monitoring, entry updates, pruning and Lens batch views keep
their identifiers. A custom repository without the tables cannot serve Lens SQL.

## New application

Before migrations, define a Laravel connection called telemetry with its own database,
credentials and short driver-specific timeouts. Prefer dedicated PostgreSQL or MySQL
capacity for multiple hosts. Leave the application default unchanged. Lens applies
TELESCOPE_DB_CONNECTION to telescope.storage.database.connection. Set the same
value in Telescope's config if it might run without Lens.

~~~dotenv
TELESCOPE_DB_CONNECTION=telemetry
TELESCOPE_LENS_ASYNC_EVENTS=true
TELESCOPE_LENS_QUEUE_CONNECTION=redis
TELESCOPE_LENS_QUEUE=lens-index
TELESCOPE_LENS_EVENT_QUEUE=lens-events
TELESCOPE_LENS_ALERT_QUEUE_CONNECTION=redis
TELESCOPE_LENS_ALERT_QUEUE=lens-alerts
TELESCOPE_LENS_REDACT_STORED=true
TELESCOPE_LENS_SEND_SOURCE=false
~~~

Run setup in a writable environment. Review and deploy generated configuration,
provider and migration files. Rebuild cached configuration after environment changes.

~~~sh
composer require devsarto/telescope-lens
php artisan telescope-lens:install --quick --storage=telemetry
php artisan telescope-lens:status --strict
~~~

The installer can scaffold Telescope. It runs only the native Telescope migration
and Lens migrations. Normal installation still uses the application's migration
ledger. An explicit pgvector connection overrides the location of vector checkpoints.
The separate Lens dashboard stays gated. Use --inject-ui to override Telescope's
layout and review customizations before using --force. AI remains optional.

Fresh local quick installs default to lens_sqlite at storage/app/telescope/telescope.sqlite.
Use persistent local disk with PDO SQLite. WAL permits concurrent reads but writers
serialize. Existing native tables and configured storage take priority. Select
--storage=existing to explicitly accept the current connection.

## Workers and recovery

Supervise separate workers for lens-events, lens-alerts and lens-index. Run
php artisan queue:work redis --queue=lens-events and the equivalent for each other
queue. Share the application encryption key with workers. Keep cache, locks and failed
jobs outside the primary database. Check Telescope's pending update queue and logging
drivers separately. Run Laravel's scheduler every minute. With shared scheduler locks,
verify every host drains its own files or invoke telescope-lens:spool:flush from a
host-local timer. Schedule telescope:prune with an appropriate retention period.

- Native recording uses CPU and writes SQL in the request or job lifecycle. Filter
  watchers and batches, limit captured bodies and set connection and statement
  timeouts. Storage failures can lose entries before the Lens hook runs. The issue
  spool cannot reconstruct missing batches.
- Deferred issue capture is opt-in. It dispatches encrypted jobs to Redis, database,
  SQS or Beanstalkd before application transaction commit. Failed enqueue or an
  unsupported driver falls back to disk. Indexing can run inline on sync. Use
  telescope-lens:sync-entries for index recovery.
- Spool files contain plaintext JSON. Protect the directory, encrypt the volume
  and monitor pending counts. Each spool defaults to 5,000 files and 72 hours.
  A full, lost or unwritable disk can lose events. Retries reuse event IDs.
- Strict status checks schema and settings. Check physical database isolation,
  worker liveness, real write access and queue lag separately.

## Optional central monitor

Keep standalone mode and set TELESCOPE_LENS_FORWARD_EVENTS=true with the app name,
HTTPS monitor URL and token from the [monitor guide](RESILIENCE_AND_MONITOR.md).
This enables deferred delivery and scheduled heartbeats. The monitor receives IDs,
classification, masked message, timing, release and environment metadata. Request
data, trace, source and breadcrumbs stay local. Heartbeats include the application
URL. Use separate tokens. Set alerts to false in the application's monitor.apps
array to suppress immediate duplicate issue alerts. Review scheduled rules separately.

Failed summaries have a separate forward/ spool and quota. Local replay continues
during a monitor outage. Drain both spools and queues before changing modes, endpoints
or keys. Agent mode sends richer data and cannot reproduce full Telescope timelines
remotely. Restrict both dashboards and MCP access. Mask fields in Telescope itself.
Lens pattern masking cannot sanitize every secret or rewrite native records.

## Moving an existing installation

1. Back up the current database, verify restore and bring Lens migrations up to date.
   Review migration history and vector connections. Keep the active connection.
2. For a clean start, run php artisan telescope-lens:install --storage=telemetry --prepare-only
   against a separate empty destination. This creates schema and a destination ledger.
   It neither copies data nor switches the application. To preserve history, restore
   a consistent database-native export of telemetry tables to a clean destination
   instead. Include indexes, constraints, sequences and checkpoints. Leave the host
   migration ledger intact and verify migration names before upgrading.
3. Pause recording, drain workers and spools and reconcile final writes. Compare row
   counts, UUIDs, batch siblings, tags, issue history and the latest sequence. Set
   TELESCOPE_DB_CONNECTION, rebuild config and restart workers and long-lived servers.
   Run strict status and verify a synthetic request in both dashboards.
4. Retain the source. To roll back, pause writes, reconcile new records, restore the
   old connection and reload all processes. Switching alone cannot merge histories.

## Production acceptance

Compare recording disabled, isolated stock Telescope, Lens with asynchronous workers
and optional forwarding under identical traffic. Include normal requests, large
query batches, exception storms and queue jobs. Warm up and repeat. Compare p50/p95/p99
response and termination times, throughput, CPU, memory, primary SQL writes, telemetry
I/O, worker lag and missing or duplicate IDs. Test slow and unreachable SQL, broker
loss, monitor timeouts, full spool and recovery.

Require zero telemetry tables or monitoring writes on the primary during normal
requests, no inline AI or monitor calls in the deferred profile, no extra application
errors and recovery within the team's latency and backlog budgets. Local SQLite
timings cannot establish production capacity.
