# Product

<!-- impeccable:product-schema 1 -->

## Platform

web

## Users

Laravel developers and the people who look after their applications, in four situations,
all of them primary:

- **After an alert or a deploy.** A developer got a Slack or mail alert, or just shipped, and
  needs to know what broke, since when, for whom, and why, fast.
- **While building.** A developer on local or staging uses it as a richer Telescope to see
  what the code they are working on actually did.
- **The daily check.** A tech lead or on-call person opens it each morning to see what needs
  attention: new and regressed issues, failing jobs, slow routes, missed scheduled tasks.
- **Solo developers and small teams.** Public Packagist users with no dedicated ops, who want
  Sentry-style monitoring without a SaaS bill.

## Product Purpose

Telescope Lens (`devsarto/telescope-lens`) turns what Laravel Telescope already records into
production monitoring a team can run on: exceptions grouped into issues that survive
`telescope:prune`, a resolve / ignore / regression lifecycle, alerts, route and job
performance, scheduled task health, search and tracing, AI root-cause analysis, and an MCP
server for coding assistants. Success: a team that used Sentry, or nothing, uses Lens to find
and fix what broke, first at the author's company, then publicly on Packagist.

## Positioning

What it wants to be known for, against Sentry:

- **Simpler, fewer clicks.** Less to learn; every number opens, in one click, the real
  request or job run behind it, on its timeline.
- **Your own database.** A Composer package: no SaaS, no data leaving your servers, no
  per-event pricing. Optionally a second server so it keeps working when the app cannot.
- **Everything Telescope saw.** Not only errors: every query, job, mail, cache call, log and
  HTTP call around an error is already recorded and one click away.
- **AI built in.** Root-cause diagnosis, AI search, similar entries, and MCP tools.

## Operating Context

A Blade page served by the application itself (`/telescope-lens`), next to Telescope, behind
the application's own gate. Used from alerts (Slack, Teams, Discord, PagerDuty, mail,
webhooks) that link into it, from GitHub / Jira issues it creates, and from AI coding
assistants through MCP. Pages today: Explore (search, filters, batch tree, timeline), Issues,
Performance (routes, scheduled tasks), Jobs.

## Capabilities and Constraints

- Laravel 11, 12, 13; PHP 8.2+; Telescope 5; SQLite, MySQL, PostgreSQL. MIT licence.
- The UI is Alpine.js in Blade partials, with no build step: it ships inside the package.
- Data lives in Telescope's tables plus Lens's own (`telescope_lens_*`); performance and job
  numbers are hourly rollups, recorded only when performance recording is on.
- Privacy: secrets are masked before anything goes to an LLM provider; Telescope's own
  hiding and filters apply.
- Terminology: issue, occurrence, regression, release, batch (everything one request, command
  or job run recorded), run / attempt (of a queued job), span, timeline.

## Brand Commitments

- Name: Telescope Lens. Its own identity: it does not need to look like Telescope.
- Light and dark themes.
- Voice: plain and exact, for developers; no marketing language inside the product.

## Evidence on Hand

- Screenshots: `docs/screenshots/` (issues, explore, performance, social cards).
- A workbench demo app (`workbench/`) that produces real requests, jobs, mail and failures.
- No customer testimonials, benchmarks or usage numbers exist: do not invent any.

## Product Principles

1. **One click to the evidence.** Every count, rate and percentile leads to the real entries
   behind it.
2. **Dense, keyboard-friendly, no fluff.** Developers live in it: tables over cards, scanning
   over scrolling, no decoration that costs space.
3. **What needs attention first.** Lead with what changed or broke; healthy things stay quiet.
4. **Never break the app it watches.** Monitoring fails silently; recording costs are bounded.
5. **Honest numbers.** Say how a figure is measured and what it leaves out.

## Accessibility & Inclusion

WCAG 2.2 AA: contrast in both themes, visible focus, keyboard reachable controls, and labels
for screen readers.
