# Changelog

All notable changes to `devsarto/telescope-lens` are documented here.

---

## [Unreleased]

### Upgrading

- Run `php artisan migrate`: migration `000009` adds `telescope_lens_jobs`, the Jobs page's
  hourly numbers. `telescope-lens:status` reports it missing until then.
- Migration `000010` adds three more tables: `telescope_lens_http` (outgoing calls per host
  and hour), `telescope_lens_queries` (query patterns per hour) and `telescope_lens_alerts_sent`
  (alert history), and one column, `telescope_lens_issues.regressed_in_release` (the release
  an issue came back in). The same `php artisan migrate` runs it. Until then the HTTP, Queries
  and Alerts pages stay empty and Releases lists no issue as having come back; nothing else
  changes. An issue that came back before this version is not listed under a release.
- **Access outside `local`.** With no `allowed_emails` and no `viewTelescope` gate, any signed-in
  user could open the dashboard in every environment not named `production`. Now nobody can: on
  a staging server, set one of the two.
- **MCP.** Run `php artisan telescope-lens:mcp-install` again. Earlier versions wrote a relative
  path to `artisan`, which fails in clients that ignore `cwd`.
- **Qdrant.** `QDRANT_COLLECTION` is now used; it was ignored, and everything went to
  `telescope_entries`. If you had set another name, run `php artisan telescope-lens:sync-entries --fresh`.
- **AI models.** The built-in LLM defaults changed, as most of the old ones were retired. A model you
  named yourself, or a published config, is kept: check it against your provider's list. OpenAI
  shuts `gpt-4o-mini` down on 14 January 2027.
- Lens now opens on the **Overview**. A link with no `view` but with a search or filter still
  opens Explore, as before. Pass `?view=explore` to open Explore with nothing in it.

### Added

- **Overview.** The page Lens opens on lists only what needs attention in the chosen period:
  new issues and issues that came back, failing jobs and scheduled tasks, routes answering 5xx
  or slower than `slow_request_ms`, failing outgoing hosts, and alerts that did not get
  through. Each group shows at most 5 rows and links to the page with the rest. It also shows
  the latest release and a footer with the period's totals. What is fine stays off the page.
- **Releases page.** Every release reported (`TELESCOPE_LENS_RELEASE`, the git commit, or
  `telescope-lens:release`) with when it was deployed. Open one to see the issues first seen
  in it and the resolved issues that came back in it (`GET /releases/issues?version=`). An
  issue stays under the release it came back in, whichever releases see it afterwards.
- **Outbound HTTP page.** Calls your application made, per host: calls, failed (a 5xx or no
  answer), 4xx, when it last failed, and p50 / p95 / slowest answer time. Failing hosts come
  first. Click a host to see its calls in Explore: each outgoing call is tagged
  `host:<host>`. Lens's own calls (alert deliveries, tickets, embeddings, the vector store,
  events sent to a monitor) are not counted, or tagged.
- **Queries page.** Query patterns: total time, executions, per run, how many runs hit them
  as an N+1 (a `select` run at least `n_plus_one_threshold` times, as for the N+1 issue), p95
  and slowest, with the call site. A pattern holds no value: values written into the SQL
  (`where email = 'a@b.c'`, `where id = 42`) are stored as `?`, like bound ones, and lists and
  multi-row inserts of any length are one pattern. Up to 10 patterns per request or job
  attempt, the costliest, and at most 2,000 new patterns an hour. Time is kept in
  microseconds, so queries under a millisecond add up. The queue worker's own statements (on
  the `jobs`, `failed_jobs` and `job_batches` tables) are left out. The page lists the first 100 patterns in the order you sort by
  (`sort`, `dir`), and says so when there are more. Click one to list its statements in
  Explore. Queries now set Telescope's `family_hash` column (the md5 of the SQL), so this
  lookup uses its index, and Explore gains a `family_hash` filter.
- **Alerts page.** Every alert and notice Lens sent: channel, why, what, and whether it got
  through (with the error when it did not). Per-channel counts sit on top, and a filter shows
  only the deliveries that failed. Kept `alerts.history_days` days
  (`TELESCOPE_LENS_ALERT_HISTORY_DAYS`, default 30).
- **One tab per page.** Overview, Issues, Explore, Releases, Performance, Jobs, HTTP,
  Queries and Alerts. Jobs and Alerts carry a count of what failed in the last 24 hours. Each
  page keeps its period, sort (from a column head or a summary figure) and open row (a job, a
  release) in the URL. Back and Forward step through them, and a link opens the same view.
- **Explore from a page.** Opening a job attempt, a host's calls or a query's statements shows
  a bar in Explore with what you are looking at, "Back to <page>" and "Show all entries".
  Leaving restores the search you had before, and the bar comes back with its step on Back,
  Forward and a reload. Job rows in Explore show how the attempt ended as a coloured label.
- **Sync jobs get a span.** A job run with `dispatchSync` (or on the `sync` connection) is
  recorded as a span inside its caller, with its own queries under it and its status set to
  error when it fails.
- **Jobs page.** Every queued job class with its attempts, failures for good, retries
  (released, timed out), run time and queue wait (p50 / p95, from a histogram per hour, as for
  routes), sync jobs included (they do not wait). Recorded with the performance numbers
  (`TELESCOPE_LENS_PERFORMANCE=true`): one statement per attempt (two for the first of an
  hour), never recorded by Telescope and never able to abort a transaction of yours, kept
  `performance.retention_days`, skipped by agents. Click a job to list each attempt of its
  latest jobs in the period, or only the attempts that failed for good
  (`GET /jobs/runs?outcome=failed`), and one to open that attempt's timeline. Runs are listed
  by when they ran, like the counts, not by when the job was queued. A job not finished yet
  is labelled Queued. Jobs are tagged with their class when queued
  (`lens:job-class:<class>`) so a job's runs are an indexed lookup; jobs queued before are
  only in Explore.
- **Queued jobs across workers.** Each attempt of a queued job is recorded on its Telescope entry:
  `attempt`, and per attempt (the first 10 as `lens_attempt_<n>`, then only the latest, as
  `lens_attempt_last`, so how the job ended is always kept) its outcome (processed, released,
  failed), start, run time, exception class, release backoff and queue wait. The first attempt waits
  from when it was queued (a `telescope_lens` stamp in the job payload, to the microsecond) less its
  delay; a retry from its release plus the backoff. A job retried with `queue:retry` or
  from Horizon keeps its attempts: the retry is numbered on from them and waits from the
  retry, not from the first dispatch. A queue is recorded by its name where the worker is handed its URL (SQS). Each
  attempt's batch is tagged `lens:job:<uuid>:<attempt>` and `lens:job-run`, also by a worker
  that handles one job and exits (`queue:work --once`, `queue:listen`), so every run of a job,
  the job that queued it and the request at the top are found by exact tags on the tag index,
  on every database, not by reading JSON. The timeline, batch tree, explain and AI explain recognise a job's run from its
  batch id alone (`dispatch_batch_id` still accepted), and `/sequence` gains `job` and
  `parent_jobs`. MCP `get_sequence` accepts `job_uuid` and names the job, its attempts and what
  queued it; `get_telescope_entry` shows where a job ran and its attempts.
- **Durations in the timeline.** Every entry has a bar for how long it took, on one scale
  (the request's measured time), failed spans in red; an entry with no measured duration has no
  bar, one measured as zero has a hairline. Telescope stores times to the second, so when each
  entry started is not known and is not drawn: entries are numbered in recorded order instead, and the
  header says the bars are not clock time. Entries keep their nesting and order.
- **Request → route.** A request's Performance tab links to its route on the Performance page
  (charts and the requests behind it).
- **Performance summary.** The Performance page opens with the application's totals: requests,
  failure rate, typical response, slowest route, queries per request. Counted by the server in the same
  read as the routes: exact request, error and query counts, and the median of the routes' histograms
  added together (not an average of the routes' medians). `GET /performance` gains `summary`; `routes` is as it was.
- **Vue errors.** `app.use(window.Lens.vue)` reports errors Vue catches in components,
  which never reach `window.onerror`.
- **Browser errors (Ingest v1).** `@lensErrors` in a layout reports JavaScript errors —
  `error`, `unhandledrejection`, Inertia failures — to `POST /api/v1/ingest/errors`, with a
  public key per application, a list of allowed origins, a limit per IP address and per key,
  and the existing body cap. Answers 202 and records on the queue. The script is
  dependency-free and cleans URLs, tokens and messages before sending; the server cleans every stored
  field again, whoever sent the request, before anything is queued. Browser errors alert only when
  asked to (`browser.alerts`, or `browser_alerts` for an application of a monitor), a key shared by two
  applications or equal to a private token is refused, an application of a monitor reports only the
  environments configured for it, the per-key limit is a strict ceiling per request, an event is counted
  once per delivery (in one transaction where the database allows it, alerts after the commit; an event whose detail rows keep failing is still counted and accepted, as before), and extension-only stacks are ignored. A request id printed by the directive ties each error to the Telescope timeline of
  the page that was loading. Documented in `docs/INGEST_API.md`.
- **Custom spans.** `TelescopeLens::span('name', fn () => …)` and `TelescopeLens::startSpan()`
  time a section of your own code. The request's timeline in Explore shows each span with
  the queries, HTTP calls and jobs that ran inside it nested under it, a fold toggle, and
  a FAILED mark when the code threw. Spans are Telescope entries of type `span`: the
  application's Telescope filters apply, and they are pruned with everything else. MCP
  tools describe them too.
- **The requests behind a route.** On Performance, picking a route lists its slowest,
  latest or failed requests that Telescope holds, with duration, queries, memory and user;
  one click opens a request on its timeline. Requests are found by a `route:METHOD /pattern`
  tag that Lens adds while performance recording is on.
- **Ingest API reference** (`docs/INGEST_API.md`): authentication, the event schema with
  every field's limit, responses, limits and safe retries for the monitor's `/ingest` and
  `/heartbeat`, so non-Laravel senders can report to a monitor. A test posts its example.

### Fixed

- **Indexing no longer queues itself for ever.** On a real queue, the worker's own deletion of an
  index job was recorded by Telescope, which queued another index job, without end.
- **Text in Arabic, Chinese or with emoji** could be cut in the middle of a character, after which
  Explore and search answered 500 and the MCP server sent an empty line.
- **`mcp-install` never damages a settings file.** One with comments was replaced by an almost empty
  one, `{}` was written back as `[]`, and the backup could be read by every user of the machine.
- **MCP server:** answers `ping`, accepts a message that arrives in parts, and no longer records
  its own queries in Telescope.
- **MySQL: the first events of a new error** arriving at the same moment were lost, all but one.
- **AI setup.** The pgvector column is made for your model's dimension (it was always 384), when you
  choose pgvector and not only when the migration runs; Qdrant works over HTTPS and is set up by
  `telescope-lens:configure`; Hugging Face uses its current API and `HF_TOKEN`; a provider chosen
  without a model gets one it has; reasoning models are asked in the form they accept; values with
  `#`, `$` or quotes are written to `.env` so that they read back the same.
- **Secrets.** Telescope no longer records Lens's own calls, whose URLs hold webhook secrets. The text
  sent to an embedding provider is masked, as it was for an LLM. So are notices (a failed scheduled
  task, the digest), and names such as `access_token`, `DB_PASSWORD` and `accessToken`.
- `authorization.gate` set to `viewTelescope` without defining it ran out of memory.
- **The Lens page ran its setup twice.** Every first load fetched everything twice, and each
  shortcut key was handled twice. Alpine already runs `init()`, and the page called it again.
- **Jobs page:** failing jobs come first (the new default sort, `attention`). Each job gets a
  "Last failed" column. A job's attempts open inline under its row, with the issue each failure
  belongs to. Jobs with the same class on different queues stay apart. The summary tiles sort
  the table. Loading, refreshing and failed loads each show. The page is keyboard-usable
  (j / k / Enter / Esc) and fits a phone.

- **Queued jobs in Explore.** Telescope stores a job's entry in the batch that queued it, so a
  worker's batch has none for the job that ran there: Explore showed that run as whatever else it
  held (the job it queued, its exception), or not at all when it ran only queries, and opening it
  led to another job's timeline. Each run is now listed as the job that ran, with its attempt and
  how that attempt ended, and opens that attempt's own timeline (`run_batch_id`, `run_attempt`).
  A worker batch's search text starts with the job that ran, so searching a job's name finds its
  runs. The job card showed the job's `tries` (its limit) as its attempt; it now shows "attempt
  2 of 3".
- **Event entries broke indexing.** Telescope stores an event's listeners as `{name, queued}`;
  search text expected plain names and threw, so a batch with an event got no search text and no
  embedding. Listeners are read in both shapes.
- **Mail recipients.** Telescope stores `from`/`to`/`cc`/`bcc` as `address => name`; search text,
  MCP summaries and the UI read a list of `{address, name}`, so recipients were missing (and the
  card showed `[object Object]`). Both shapes are read.
- **Entry details.** An event's payload (Telescope's `payload`, read as `data`) and a failed job's
  error (an object, shown as `[object Object]`) now show.
- **Job names and failures.** Search text, the AI digest and MCP lists read the job's name from
  `name`, where Telescope stores it (they read `displayName`, so jobs were indexed as
  "UnknownJob"), and index a failed job's message from the exception array Telescope stores.
- **Released attempts are stored as their own batch**, as Sentry closes each attempt. Telescope
  stored a released attempt's queries and exception with whatever the worker stored next, often
  another job's run; Lens now stores them at the worker's next loop (or when it stops), after the
  worker has reported the exception, and stops recording until the next job, as Telescope does after
  a finished one. A worker run with `--once` is stored by Telescope when the process ends, as before.
  The job's `updated_batch_id` still names the run that finished it.
- **A job that fails for good keeps its exception.** Telescope stored the failed run before the
  worker reported the exception, so the batch had none. Lens holds Telescope's store back until
  the worker's next loop (or its stop), so the exception is stored with the failed run.
- **Timed-out attempts are recorded.** An attempt the worker kills for running past its timeout
  is recorded (`outcome: timed_out`) and its batch is stored as the worker stops; nothing of it
  was stored before. The next attempt's queue wait is not known (it depends on `retry_after`).
- **Laravel 11 backoff.** Laravel 11's release event carries no backoff: it is worked out from the
  job's own backoff, else from the worker's `--backoff` (read from `queue:work` / `horizon:work`'s
  command line).
- **Issues from a worker** are filed under the job that ran, not under a job it queued: live (an
  exception in a released attempt that had queued a job) and in `telescope-lens:issues:backfill`.
- Queue wait in the timeline (`queue_wait_ms`) is the wait JobTracer records; it read a
  `queued_at` field that nothing writes.
- **Event times from agents with an offset.** `…10:00Z` and `…12:00+02:00` are one instant; they are now
  stored in the application's timezone, as every other time is, instead of as the sender's wall clock.
  Rows stored before this keep the value they were stored with.
- **Timeline rows were squeezed to the width of their text** (Alpine's `:style` replaced the
  row's `flex:1`), and every offset read `0ms` because Telescope stores times to the second.
- The Performance page's "Per min" read `<0.01` on every route; it is now a rate (`3/h`, `12/min`).
- **Lens no longer points back at Telescope.** New logo and favicon; the "Back to Telescope",
  "Open in Telescope" and `↗` links are gone from the header, entries, timeline and batch tree.
- **Explore showed 3 exceptions where the type menu said 120.** Telescope keeps only the
  latest occurrence of a repeated exception on its index, and the dashboard's `index_only`
  flag was applied as a filter, so picking a type or searching listed one row per exception.
  `index_only` now only picks one row per batch in the default view; a type list or a
  keyword search shows every entry.
- **Explore type counts ignored the other filters.** "exception (120)" stayed 120 under
  "Last hour", a date range, a user or a tag. The counts now follow those filters and
  refresh with each search; the selected type stays in the menu at 0.
- **"Open issues by level" did not match the list.** Its counts are open issues, but a
  click kept the current tab (Resolved or Ignored), and the panel ignored the search, type
  and assignee filters. A click now opens the Unresolved tab at that level (a second click
  clears it), the picked level is marked, and the panel uses the list's filters.

## [1.3.0] — 2026-12-18

### Added

- **Measured durations for commands and queued jobs.** Telescope records no run time for
  either. Lens now times them and stores `duration` on the entry, so the timeline shows
  "412ms total" for a command or job batch, not a span rounded to whole seconds.
- **Explore errors say what failed.** A rejected or failed search, such as HTTP 429 or 500,
  shows the reason and a Try again button. It no longer shows "No entries found".
- **A clear button in the Explore search box.**

### Fixed

- **Explore request durations.** The total and the badge showed the span between entries.
  Telescope stores entry times to the second, so a 13 ms request read "1.00s". They now
  show the request's measured duration, and "≈" marks a value that is only a span.
- **Explore times in non-UTC apps.** Entry times were sent without a timezone, so the
  browser read them as its own local time ("2h ago" for a request made minutes earlier).
  They are now sent as ISO 8601 with the app's offset.
- **Status filter on SQLite.** Telescope stores `response_status` as a number, and SQLite
  never equates `500` with `'500'`, so the filter found nothing.
- **User ID filter with UUID or ULID ids.** The id was cast to an integer, so `01HV…`
  became 0 and the filter was silently dropped.
- **Keyword search kept only words of four letters or more,** so `checkout 500` searched
  for `checkout` alone. Codes and short names such as `500`, `SKU` and `PUT` now count.
- **Keyword search stopped at the page size.** It said nothing about further matches and
  had no Load more. It now pages, in recording order.
- **AI search with `index_only=1`** searched every entry, not only the indexable ones.
- **Stale Explore results.** A slow, older search could replace the list of a newer one.
  Only the latest search now fills it.
- **Contradicting Explore filters.** Range and From/To now clear each other; the server
  had silently used only the range. Choosing a type clears Status, Method or Level when
  they cannot match it, and hides those fields. Text filters apply on Enter or on leaving
  the field, not only on Enter.
- **Duplicate query groups** were keyed by the SQL with its values, so one N+1 showed as
  many groups of one. They now use Telescope's query hash, as the N+1 count does.
- **Caller paths** outside `base_path()` showed as full machine paths. They are now
  relative to the project.
- **Dashboard layout.** The Issues filter bar touched the top border. A long issue title
  squeezed the header to one letter per line at 1024 px. Detail tabs clipped on narrow
  screens. Buttons and fields collapsed at 390 px. Explore filters are aligned on one row
  at 1440 px and in two columns on phones.
- **Dark mode.** The issue Context and Failing test text was near-black on a dark background.
- **The failing-test header** said "Seen 1 times by 1 users".
- **A fresh install showed an issue from Telescope itself.** During `composer require`,
  Telescope writes before its tables exist; that `QueryException` became the first issue
  in the backlog. Query failures on Telescope's and the package's own tables are no
  longer turned into issues; they stay in the Laravel log, and `telescope-lens:status`
  reports the storage.
- **The failing test listed the session query, with the visitor's session id.** Queries on
  the session, cache, queue and Telescope tables are left out of "Seed the rows they read".
- **The "occurrences per hour" caption** stayed on the issue list when the narrow layout
  hid the sparklines.

---

## [1.2.0] — 2026-12-17

Run `php artisan migrate` before restarting workers. Migration `000007` adds scheduled-task
history. Migration `000008` tracks skipped and overlapping runs and records ticket deliveries.

### Upgrading from 1.1

- **AI stays off until you choose it.** An `OPENAI_API_KEY` or `HF_TOKEN` in the app no longer
  turns the LLM or embeddings on. If you relied on that, set `TELESCOPE_LENS_PROVIDER=openai`
  (or `TELESCOPE_LENS_LLM_DRIVER` / `TELESCOPE_LENS_EMBEDDING_PROVIDER`). `telescope-lens:status`
  says so when it finds such a key.
- **One prefix.** Every setting is now named `TELESCOPE_LENS_*`. The older `TELESCOPE_AI_*`
  names still work; when both are set, `TELESCOPE_LENS_*` wins. `telescope-lens:configure`
  renames the old lines it rewrites.
- **A config published before 1.2 keeps the old behaviour.** Laravel merges package config
  shallowly, so a `config/telescope-lens.php` from 1.1 still reads only `TELESCOPE_AI_*` and
  can turn AI on from an app's own key (1.1.0 turned it on by default). `status` and
  `install` say so; update it with `php artisan vendor:publish --tag=telescope-lens-config --force`
  and re-apply your changes. Until then `configure` keeps writing the names it reads.
- **AI analysis needs the manage gate.** With `authorization.manage_gate` set, "AI root
  cause" and "AI explain" need that gate too, since each call costs money.
- **Snooze "until N users" means N more**, like "N more occurrences". Before, it was a
  total, so a number at or below the current count woke the issue at once.

### Storage and delivery

- Added dedicated Telescope storage setup, schema preparation and strict status checks.
  Quick installation leaves the Telescope layout intact. Use --inject-ui to opt in.
- Added encrypted issue jobs and optional forwarding with independent summary retries.
- Issue masking defaults on in production and agent mode. Monitor delivery requires
  verified HTTPS outside local and testing environments. Review [upgrade steps](docs/ISOLATED_STORAGE.md).

### Fixed

- Count failed scheduled commands once, wait for background completion, and omit
  durations when overlapping runs cannot be identified. Respect deliberate skips
  and detect overdue tasks even when their interval is shorter than the grace period.
- Coordinate ticket creation across workers and reuse saved tracker results on retry.
  A snooze ending no longer increases regression counts or sends regression comments.
- Keep weekly chart totals consistent with the route table, cancel superseded requests
  and support immutable Laravel dates.
- `issues:backfill` now adds older history to issues that live capture opened first,
  and a second run still adds nothing.
- An agent's spool no longer stalls behind events captured for the local database
  before a switch to agent mode: they move to `spool/held` and the rest are delivered.
- The package's own error logs (embedding and Qdrant failures) are no longer recorded
  as issues in your application.
- `telescope-lens:status` shows tracker writes that need checking with `tickets:reconcile`.
- Scheduled tasks limited to other environments (`->environments('production')`) are no
  longer reported as missed, and nor is any task while the app is down for maintenance
  unless it runs in maintenance mode.
- Unnamed closure tasks on the same schedule keep separate rows, named by where they are
  defined. Closures added in a loop share a place, and moving one renames its row: give
  them `->name('…')` for a stable row. A task removed from the schedule or given a new time
  leaves the dashboard a day later.
- The batch "AI explain" button works again: its route accepted only GET while the dashboard
  sent POST. It is now POST only, so a link or image tag cannot start a paid LLM call.
- Spike rules read an issue's hourly count once per occurrence, however many there are.
  Before, each spike rule ran its own query. A storm still costs one read per occurrence.

### Added

- **A failing test from an issue.** `telescope-lens:issues:test ID` and the MCP tool
  `write_failing_test` write a Pest test that replays the issue's recorded HTTP request or
  artisan command and lists the SQL it ran so you know what to seed. It fakes the exception
  handler and fails while the issue's exception is still reported, or when the request is
  stopped before the code (auth, CSRF, a missing row). Where it needs you first (a signed-in
  user, a pruned occurrence, an issue that is not an exception) it is marked incomplete and
  says why. No AI is used; recorded values are masked as on the LLM path and written as safe
  PHP literals. Also on each issue's page (**Write test**, with Copy). The generated test
  needs Laravel 11.4 or later (`Exceptions::fake()`).

- **Automatic Jira bugs.** `TELESCOPE_LENS_JIRA_AUTO=high|medium|all` opens a bug by itself
  for new issues at that level or above (`high`: crashes, critical logs, unhandled
  exceptions; `medium`: every error; `all`: performance warnings too). One bug per issue,
  a comment on it when a resolved issue comes back, production only by default
  (`TELESCOPE_LENS_TICKET_AUTO_ENVIRONMENTS`), at most 10 an hour
  (`TELESCOPE_LENS_TICKET_AUTO_MAX_PER_HOUR`), opened from a queued job. Off by default.
  The same for GitHub with `TELESCOPE_LENS_GITHUB_AUTO`.
- **Tickets from alert rules.** A channel of type `jira` or `github` opens a ticket for
  whatever a rule sends it (any rule filter: class, route, tag, users affected…). It acts
  only when a rule names it; "every channel" alerts and notices never open tickets.
- Automatic ticket jobs retry confirmed rejections twice on a real queue. If Jira rejects
  the assignee, Lens tries again without the assignment. Use
  `telescope-lens:tickets:reconcile` to review writes with uncertain outcomes.
- **Ticket assignee.** `TELESCOPE_LENS_JIRA_ASSIGNEE` (account ID) or
  `TELESCOPE_LENS_GITHUB_ASSIGNEE`; when the issue is assigned in the dashboard to an
  e-mail Jira knows, the bug goes to that person. Applies to the button too.
- **Performance charts.** Requests (5xx in red) and response time (p95, p50) over the
  chosen period, with a hover tooltip; click a route to chart it alone.
  New endpoint `GET /performance/series`.
- **Scheduled-task run history.** The last 50 runs of each task, shown as a strip of bars
  (duration, failures in red) on the Performance tab.
- **Issues overview.** Before an issue is picked, the right panel sums up the last 24
  hours: occurrences, new issues, issues that came back, open issues by level and the five
  loudest. New endpoint `GET /issues/overview`.
- `GET /issues` returns how many issues each filter choice would leave (`facets`).
- **Levels** documented in `docs/ISSUES_AND_ALERTS.md`: what gives each level, and that
  every level is recorded and alerted.
- Demo app: `vendor/bin/testbench lens:demo-seed --fresh` fills every screen with two
  weeks of made-up history. Not part of the package.

### Changed

- **Issues tab filters.** One row of filter menus (Level, Type, Environment, App,
  Assignee, Sort), each choice with its count, replacing the native dropdowns. A Type
  filter is new; the App filter appears only when there is more than one app. The
  Refresh button is gone (the list refreshes by itself).
- Crash issues from files outside the app show a short path; issues with no affected
  users (jobs, commands, crashes) no longer say "0 users".

### Documentation

- **`docs/RESILIENCE_AND_MONITOR.md`**: what happens when the database, PHP or the server
  fails, and how to set up a monitor server. The spool, crash capture, agent / monitor
  mode and heartbeats shipped in 1.0.0 but were not documented anywhere.
- `telescope-lens:heartbeat` warns when the monitor URL is not HTTPS (outside `local`).

The README had fallen behind the code:

- MCP writes are **off by default** (`TELESCOPE_LENS_MCP_ALLOW_WRITES=true` to allow
  `update_issue_status`); the README and MCP guide said the opposite.
- The README intro still described "mail and Slack alerts" and "four tables, no agent".
- Missing commands (`release`, `spool:flush`, `heartbeat`, `monitor:check`) and API
  endpoints (assign, comments, snooze, merge, bulk, delete, releases, apps, ingest).
- The queue default is your application's queue, not `sync`; spikes count the last 60
  minutes, not the current clock hour; recording does make a network call in agent mode.
- The architecture diagram now shows capture, the spool and the monitor.
- "What this is not" listed limits that are gone (database down, fatal errors, no
  performance monitoring).
- MariaDB is no longer listed as supported: it is not tested.

---

## [1.1.1] — 2026-12-15

### Changed

- **The installer chooses no AI for you.** One question, "Set up AI features now?",
  defaults to no; with no, the embedding provider and LLM are set to `none` and the vector
  store questions are skipped. Every provider list now starts on, and pre-selects, "None".
  Before, pressing Enter configured pgvector, OpenAI embeddings and OpenAI as the LLM.
- **MCP wiring defaults to no** in the installer, because it edits your AI CLI's own
  settings file. `php artisan telescope-lens:mcp-install` does it whenever you want.
- **No provider unless you set one.** With nothing in `.env`, the embedding provider is
  now `none` (was Hugging Face) and the LLM is `none` (was OpenAI). Apps that relied on
  the old defaults keep them: Hugging Face is still used when `HF_TOKEN` is set, OpenAI
  when `OPENAI_API_KEY` is set.
- `telescope-lens:configure` asks for the embedding provider first and the vector store
  only when there will be embeddings.
- `telescope-lens:status` no longer checks Qdrant or vector sync when nothing is embedded.

---

## [1.1.0] — 2026-12-15

Run `php artisan migrate` (three new tables: `telescope_lens_alert_log`,
`telescope_lens_perf`, `telescope_lens_cron`). Without new configuration, alerts behave
exactly as in 1.0.0 and performance timing stays off.

### Added — alerting

- **Named channels** (`alerts.channels`) of any type, including three new ones:
  **Microsoft Teams** (Adaptive Card), **Discord** (embed, mentions disabled) and
  **PagerDuty** (Events API v2, one incident per issue). Several Slack rooms or mail lists
  are now possible.
- **Alert rules** (`alerts.rules`): triggers `new`, `regression`, `spike`, `users`,
  `unresolved_for` (escalation) and `app_silent`; filters on environment, app, level, type,
  class, culprit, handled and tags; per-rule channels and cooldowns.
- **Digest**: `TELESCOPE_LENS_DIGEST=daily|weekly`, `telescope-lens:alerts:digest`.
- **Create GitHub issue / Jira ticket** from an issue; the link is kept on the issue.
- `telescope-lens:alerts:evaluate`, scheduled every five minutes: escalation rules and
  snoozes that end on a date (these used to end only on the next occurrence).

### Added — performance and scheduled tasks

- **Performance** (`TELESCOPE_LENS_PERFORMANCE=true`, off by default; sample rate
  `TELESCOPE_LENS_PERFORMANCE_SAMPLE`): an hourly rollup per route, and a Performance tab
  with requests per minute, error rate, p50 / p95 / p99, slowest and queries per request.
  `GET /performance`.
- **Performance issues**: slow requests, slow queries and N+1 queries are recorded as
  issues of type `performance`, pointing at the line that ran the query. They alert only
  through a rule with `'type' => 'performance'`.
- **Scheduled tasks**: each task's last run, duration, failures and runs that never
  started, shown on the Performance tab; notices on failure, missed run and recovery
  (rule trigger `cron`).

### Added — dashboard

- Filters for environment, application, level and assignee; tag filter by clicking a tag.
- Checkboxes and a bulk bar: resolve, ignore, reopen or delete several issues.
- The list refreshes every 30 seconds while the tab is visible.
- In an issue: assignee (with "Assign to me"), comments and full history, snooze (for a
  time, N more occurrences or N users), resolve in next release, merge and split off
  duplicates, delete, tag distribution, breadcrumbs, the cause chain, attached context,
  and stack frames linked to the repository when `TELESCOPE_LENS_REPOSITORY_URL` is set.

### Fixed

- The webhook docs described the old `sha256=` signature. The header has been
  `t=<unix>,v1=<hmac of "t.body">` since 1.0.0; the docs now say so and show
  `AlertSender::verifySignature()`.

---

## [1.0.0] — 2026-12-15

Telescope Lens becomes an error tracker: exceptions are grouped into issues that outlive
Telescope's pruning, and it can tell you about them by mail, Slack or webhook.

First public release. If you ran a pre-release build from `main`, run `php artisan migrate`
(four new tables). Nothing else is required;
alerts stay silent until a channel is configured.

### Added — issues

- **Issues.** Every exception Telescope records is grouped by exception class and the
  application code that threw it (class and method of the top three application frames;
  line numbers and messages are not part of the fingerprint). Each issue keeps its
  occurrence count, users affected, first / last seen, release, an hourly trend, the last
  50 occurrences and a snapshot of the latest one (stack, code at the throw site, request).
  Stored in `telescope_lens_issues`, `_issue_events`, `_issue_users` and `_issue_stats`,
  so issues survive `telescope:prune`.
- **Lifecycle.** `unresolved`, `resolved`, `ignored`. A resolved issue that happens again
  reopens and is counted as a regression.
- **Issues view** in the dashboard: list with per-issue sparkline, search, status tabs and
  sorting; detail with 24-hour / 14-day chart, stack trace, code, recent occurrences that
  open the full batch in Explore; resolve / ignore / reopen; deep links
  (`?view=issues&issue=42`); `j` / `k` / `Esc` shortcuts.
- **AI root cause** per issue (`POST /issues/{id}/analyse`), cached on the issue.
- An issue points at the first frame in application code (`app/Services/…:44`), not at the
  framework file that threw; the real throw site is kept and shown next to it.
- `TelescopeLens::fingerprintUsing()` to override grouping; `issues.ignore_exceptions`
  to keep exception classes out.
- Release tracking: `TELESCOPE_LENS_RELEASE`, or the short commit from `.git`.
- API: `GET /issues`, `GET /issues/{id}`, `POST /issues/{id}/status`,
  `POST /issues/{id}/analyse`.
- Commands: `telescope-lens:issues`, `telescope-lens:issues:backfill`,
  `telescope-lens:issues:prune`.
- MCP tools: `list_issues`, `get_issue`, `update_issue_status` (the last can be turned off
  with `TELESCOPE_LENS_MCP_ALLOW_WRITES=false`).

### Added — alerts

- **Mail, Slack (incoming webhook) and generic webhook alerts** for new issues,
  regressions and spikes. Per-issue throttling (`alerts.throttle_minutes`), a global
  hourly cap (`alerts.max_per_hour`), HMAC-signed webhook bodies
  (`X-Telescope-Lens-Signature`), delivery in a queued job with per-channel retry.
- `IssueAlertRaised` event for custom channels.
- `telescope-lens:alerts:test` sends a sample alert to each configured channel.

### Added — privacy and safety

- **Redaction** of e-mail addresses, bearer / basic credentials, API keys, JWTs, card
  numbers, long hex secrets and `password=`-style values in everything sent to an LLM
  (`privacy.redact`, `privacy.redact_patterns`).
- `privacy.llm_analysis` turns AI explain and AI root cause off; `privacy.send_source`
  keeps source code out of issue analysis.
- Embedding circuit breaker: after `embedding.failure_threshold` consecutive failures,
  embedding pauses for `embedding.failure_cooldown` seconds.

### Fixed

- **`php artisan migrate` failed on a fresh database, and on `migrate:fresh`.** Telescope
  publishes its migration stamped with the install date, so the package's 2024-dated
  migration ran first and tried to alter a `telescope_entries` table that did not exist
  yet. The migration now skips when the table is missing, and the column is added as soon
  as the migration run finishes.
- **The package could not be installed next to Guzzle 8** (allowed by Laravel 13).
  `guzzlehttp/guzzle` is now `^7.0|^8.0`.
- **The `afterStoring` hook never ran in applications with Telescope's ModelWatcher
  enabled** (the default). Telescope stops calling hooks at the first one that returns a
  falsy value, and ModelWatcher's returns nothing. The package's hook is now registered
  first and returns `true`. With ModelWatcher enabled, new entries were indexed only by
  `sync-entries`.
- Request / job content was JSON-encoded twice in the hook (Telescope has already encoded
  non-exception entries by then), so the dashboard's own requests were not excluded from
  indexing.
- `sync-entries --fresh` / `--reindex` re-dispatched every batch, but each job skipped
  itself because its search text was unchanged — after `--reindex` the vector store stayed
  empty. The job now takes a `force` flag.
- A failed embedding was never retried: the search text was written before the embedding
  call and its presence was treated as "done". Embedding success is now recorded in
  `telescope_vectors` (which nothing wrote to for the Qdrant driver) and that checkpoint
  decides.
- With the default configuration (Hugging Face, no token) every recorded batch attempted
  an embedding and logged a failure. With no usable provider, only the keyword search text
  is written.
- The exception `family_hash` passed from the hook was always null (it is a method on
  Telescope's exception entry, not a property), and vectors stored the request's family
  hash instead of the exception's.
- `SourceMapResolver` gave every class and function an end line of `PHP_INT_MAX`, so a
  stack frame could be attributed to the wrong method.
- `telescope-lens:status` and `telescope-lens:prune` crashed on `components->table()`.
- The page no longer scrolls sideways below 1140px (inherited `min-width` from Telescope's
  stylesheet).

### Changed

- **Supported versions are now Laravel 11, 12 and 13 with Telescope 5.** Earlier releases
  declared Laravel 9 and 10 and Telescope 4 and 6 without testing them.
- `telescope-lens:install --quick` is a no-AI install: it sets the embedding and LLM
  providers to `none` unless they are already configured, instead of pointing at an Ollama
  server that may not be running. It selects `pgvector` only on PostgreSQL.
- `IndexBatchJob` writes the keyword search text whether or not an embedding provider is
  configured.
- `BatchAnalysisService` takes a `Redactor`; the pgvector connection defaults to
  Telescope's connection.
- The package version has one source (`TelescopeLens::VERSION`) used by the dashboard,
  `php artisan about` and the MCP handshake (which reported `0.1.0`).
- Added `LICENSE` (MIT), a GitHub Actions test workflow, and a `workbench/` demo
  application (`composer serve`).

### Internal (carried over from the unreleased refactor)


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

## Pre-release 2.0.0 — 2026-04-28 (never tagged)

### Breaking changes

- **Routes removed:** `/family` and `/batch` endpoints have been removed. Use `/batch-tree` and `/sequence` instead.
- **Vector point ID semantics changed:** vectors are now indexed at batch granularity using `batch_id` as the point ID (previously entry UUID). If you have an existing `telescope_vectors` table or Qdrant collection from `1.x`, you must drop and recreate it and rerun `sync-entries`.
- **pgvector index changed from IVFFlat → HNSW.** Migration 2 handles the upgrade path automatically.
- The interactive installer now prefers `pgvector` on PostgreSQL. (The config default remains `qdrant`.)
- **PHP minimum raised from `^8.1` → `^8.2`.**
- `BatchExpander` is internal; batch sibling expansion for listings is handled in `EntryQueryService`.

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

## Pre-release 1.x (never tagged)

Initial release. See git history for details.
