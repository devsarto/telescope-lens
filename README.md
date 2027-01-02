# Sarto Lens

Error tracking and monitoring for Laravel, on your own server.

**Version 2.0 is being built on this branch. It has no release yet, and can be tried: see [Sarto Lens 2.0](#sarto-lens-20).**

## The released version, 1.x

The released 1.x versions have the name Telescope Lens, and still install:

```bash
composer require devsarto/telescope-lens:^1.3
```

See the [v1.3.0 documentation](https://github.com/devsarto/telescope-lens/tree/v1.3.0#readme). The code is on the
[`1.x` branch](https://github.com/devsarto/telescope-lens/tree/1.x).

**Limit who can open the dashboard.** In v1.3.0, with no `allowed_emails` and no `viewTelescope` gate, any
signed-in user can open it in every environment not named `production`. Publish the config with
`php artisan vendor:publish --tag=telescope-lens-config`, then set `authorization.allowed_emails` in
`config/telescope-lens.php`.

v1.3.0 has other known problems that are fixed only on the `1.x` branch: see
[its changelog](https://github.com/devsarto/telescope-lens/blob/1.x/CHANGELOG.md).

## Sarto Lens 2.0

2.0 is written from scratch and replaces 1.x. There is no upgrade path from 1.x.

- **Nothing in your application's database.** No tables and no migrations. Lens keeps its data in its own file.
- **No Laravel Telescope.** Lens records what it needs by itself.
- **Your application comes first.** A request only adds one message to a local file. A separate
  program, `lensd`, written in Go for Linux, does the rest at low priority and with limits on memory and disk.

What works today, on Laravel 11, 12 and 13:

- Errors, grouped into issues, with the commit they came from. Requests, queued jobs, commands and scheduled tasks, with
  their queries, log messages, HTTP calls, mails, notifications and use of the cache.
- A dashboard with a login: issues, what ran and how long it took, and search.
- Alerts about new issues, and those that come back, by Slack, mail or a webhook. They are set up on the dashboard.
- A button that creates a task in Jira or ClickUp for an issue.
- Errors from browsers, linked to the Laravel request they belong to: [one setting, one line in a page, and one block for
  nginx](docs/browser.md).
- An AI assistant in your editor can ask what is broken, slow or failed, over MCP: [one line](docs/mcp.md).

What does not yet:

- There is no release. You build `lensd` once yourself, with one script.
- Nobody has used it for long on a real server. Try it beside what you have now.
- Errors from browsers show the built files, not your source: there are no source maps.

**[The guide](docs/server.md)** has all of it: on a laptop, on a server behind nginx, deploys, backup, a week beside
Telescope, and how to take it out again. The [changelog](CHANGELOG.md) shows what was added.

## Security

See [SECURITY.md](SECURITY.md) for how to report a vulnerability.

## License

MIT. See [LICENSE](LICENSE).
