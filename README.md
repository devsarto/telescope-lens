<p align="center"><img src="docs/images/cover.png" alt="Sarto Lens: from the error, to the line, to the commit. Error tracking and monitoring for Laravel, on your own server."></p>

<p align="center">
<a href="https://github.com/devsarto/sarto-lens/actions/workflows/tests.yml"><img src="https://github.com/devsarto/sarto-lens/actions/workflows/tests.yml/badge.svg?branch=main" alt="Tests"></a>
<a href="https://github.com/devsarto/sarto-lens/releases"><img src="https://img.shields.io/github/v/release/devsarto/sarto-lens?color=4f46e5" alt="Latest release"></a>
<img src="https://img.shields.io/badge/Laravel-11%20%7C%2012%20%7C%2013-f9322c" alt="Laravel 11, 12 and 13">
<img src="https://img.shields.io/badge/PHP-8.2%2B-777bb4" alt="PHP 8.2 or later">
<a href="LICENSE"><img src="https://img.shields.io/badge/license-MIT-4f46e5" alt="MIT license"></a>
</p>

<p align="center"><a href="#quick-start">Quick start</a> | <a href="#features">Features</a> | <a href="#documentation">Documentation</a> | <a href="CHANGELOG.md">Changelog</a></p>

Sarto Lens shows you what breaks in your Laravel application, what is slow, and which commit likely did it. No account, no
event quota, and no tables in your database.

## Quick start

```bash
composer require devsarto/sarto-lens
php artisan lens:install
php artisan lens:user you@example.com
php artisan lens:start
```

Open <http://127.0.0.1:4880>. Needs Linux (x86-64 or ARM64), PHP 8.2+ and Laravel 11, 12 or 13.
Going live? [Put it on a server](docs/server.md).

## Features

### Errors, grouped into issues

One issue per cause: how often, how many people, since when. Assign it, snooze it, or resolve it. It reopens by itself if it
comes back.

<picture><source media="(prefers-color-scheme: dark)" srcset="docs/images/issue-dark.webp"><img src="docs/images/issue.webp" alt="An issue: 190 payment timeouts that hit 158 people, rising in the last hours"></picture>

### The line, and the commit behind it

The code that threw, the release it began in, and links to who last changed those lines on GitHub, GitLab or Bitbucket.

![The failing line in StripeGateway.php, and below it the likely commit](docs/images/commit.webp)

### Everything that happened in a request

Every query, HTTP call, cache hit and log line in order, with its duration. Jobs, commands and scheduled tasks too.

![The timeline of a failed checkout that took ten seconds](docs/images/timeline.webp)

### What is slow

P50, P95 and P99 for each route. Slow requests and N+1 queries become issues by themselves.

<picture><source media="(prefers-color-scheme: dark)" srcset="docs/images/performance-dark.webp"><img src="docs/images/performance.webp" alt="Requests, errors and response times for each route"></picture>

### And the rest

| | |
|---|---|
| **Jobs** | Failures, retries, run time and queue wait for each class |
| **Scheduled tasks** | What failed, and what never started |
| **Queries and HTTP** | Which statements cost the most, which services do not answer |
| **Releases** | New and returning issues in each version |
| **[Browser errors](docs/browser.md)** | JavaScript errors with source maps, linked to their Laravel request |
| **[Alerts](docs/alerts.md)** | Slack, mail or webhook, with quiet hours and a daily summary |
| **[Jira and ClickUp](docs/alerts.md#create-tasks-in-jira-or-clickup)** | Create a task from an issue with one click |
| **Failing test** | Turn an issue into a Pest test |
| **[Backup](docs/backup.md)** | An encrypted copy each night to your own S3 storage |

### Ask your own AI assistant

Lens speaks [MCP](docs/mcp.md), so Claude Code, Cursor and others can read it. Lens itself contacts no AI.

```bash
claude mcp add lens -- php artisan lens:mcp
```

> What broke since yesterday, and which commit likely caused it?

## Safe to run in production

- **Your visitors do not wait for it.** A request only adds a line to a local file. A separate program, `lensd`, does the
  rest at the lowest priority.
- **It stays small.** `lensd` uses one core, aims for 64 MB of memory, and limits its disk space.
- **It stays private.** Data stays on your server, with passwords and tokens masked. Headers, sessions, mails and query values
  are recorded [only if you choose them](docs/privacy.md).

## When it is not for you

Lens runs on Linux only, for one application on one server. It has no session replay and no SDK for mobile apps. It is new, so
run it beside your current tool first.

## Documentation

| | |
|---|---|
| [On a server](docs/server.md) | Keep it running, nginx, deploys, updates, removing it |
| [Alerts and tasks](docs/alerts.md) | Slack, mail, webhook, Jira, ClickUp |
| [Browser errors](docs/browser.md) | Blade, Vite, source maps |
| [AI assistants](docs/mcp.md) | Editors, servers, what an assistant can see |
| [Backup and restore](docs/backup.md) | Nightly copies, moving to a new server |
| [Privacy](docs/privacy.md) | What is recorded, and how to record more |
| [Settings](docs/settings.md) | Every setting, with an example |

To look at offline: [the illustrated guide](docs/guide.html) and [how Lens works inside](docs/architecture.html).

## Contributing

Bug reports and pull requests are welcome: see [CONTRIBUTING.md](CONTRIBUTING.md). Report a vulnerability as
[SECURITY.md](SECURITY.md) says. Sarto Lens is [MIT licensed](LICENSE).
