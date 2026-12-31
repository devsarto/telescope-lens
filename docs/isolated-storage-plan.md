# Isolated Telescope storage delivery

Branch `docs/accuracy-and-resilience`, based on `4fac9ee`. Local work only, December 16, 2026.
No linked issue or existing branch PR. The working tree also contains the unreleased 1.2 work.

Keep Laravel Telescope 5 and its standard SQL repository. Preserve existing data and both
dashboards. The application controls the connection, recording policy and production access.
No live cutover, release, custom repository or replacement agent package is in scope.

1. Configure one native storage connection, provision a fresh installation and verify the
   schema. Preserve the existing connection unless explicitly preparing a destination.
2. Decouple event processing and forwarding from requests. Retain local features in hybrid
   mode and recover delivery failures without duplicating issues.
3. Document setup, privacy, cutover, rollback and measurement. Exercise native storage,
   queue failures and replay in isolation, then run the package suite.

References: [architecture](ARCHITECTURE.md), [resilience](RESILIENCE_AND_MONITOR.md),
[Laravel Telescope](https://laravel.com/docs/12.x/telescope).

## Local verification

Implemented the three steps above. [Operations guide](ISOLATED_STORAGE.md).
Self-review on Laravel Telescope 5.19.0 with SQLite. The package suite passed
406 tests and 1,540 assertions. PHP lint passed for all 55 changed PHP files.
The storage fixture exercises a fresh temporary Laravel host, native entry lookup,
monitoring and pruning, schema preparation, queue encryption and transaction rollback.
HTTP failures and recovery use fakes. The queue transaction test uses Laravel's
database queue with an isolated SQLite database.

A local timing probe measured Telescope::store for a single synthetic request entry
with watchers disabled, AI off, SQL and queue in memory and no worker running. After
20 warmups per mode, 300 samples gave the following median and p95 in milliseconds.

| Mode | Median | p95 |
| --- | ---: | ---: |
| Stock repository without Lens hooks | 0.066 | 0.071 |
| Lens inline keyword indexing | 0.331 | 0.368 |
| Lens database queue dispatch | 0.160 | 0.184 |

The probe found 320 queued jobs, 320 inline indexed rows and zero telemetry tables
on the default connection. These results exclude request handling and deferred
worker cost. PostgreSQL, MySQL, Redis, multi-host contention, sustained load and
live cutover remain unverified. No deployment, release, PR or external ticket.
