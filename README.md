# Sarto Lens

Error tracking and monitoring for Laravel, on your own server.

```bash
composer require devsarto/sarto-lens
php artisan lens:install
php artisan lens:user you@example.com
php artisan lens:start
```

Then open <http://127.0.0.1:4880>. It needs Linux on x86-64 or ARM64, PHP 8.2 or later, and Laravel 11, 12 or 13.

- **Nothing in your application's database.** No tables and no migrations. Lens keeps its data in its own file.
- **Your application comes first.** A request only adds one message to a local file. A separate program, `lensd`, does the
  rest at low priority and with limits on memory and disk. `lens:install` downloads it and checks its SHA-256 sum.
- **Your data stays on your server**, with secrets masked. What can be about a person is sent only when you
  [choose it](sdk/laravel/config/lens.php), with `LENS_SEND`.

## What it does

- **Issues.** Errors, grouped, with the source around them, the request they came from and the release they began in. Assign,
  snooze, comment, merge, resolve for the next release. The page names the commit that likely caused one, with a link.
- **Everything that ran.** Requests, queued jobs, commands and scheduled tasks on a timeline: queries with their file and
  line, log messages, HTTP calls, mails, cache, changed models. N+1 queries and slow requests become issues too.
- **Errors from browsers**, linked to the Laravel request they belong to, [with source maps](docs/browser.md).
- **Alerts** by Slack, mail or a webhook, and a button that creates a task in Jira or ClickUp.
- **Your own AI assistant** can ask what is broken, slow or failed, [over MCP](docs/mcp.md). Lens itself contacts no AI.
- **A backup** every night to a storage of your own.

**[The guide](docs/server.md)** has the rest: a server behind nginx, deploys, backup, a week beside Telescope, and how to
take it out again. The [changelog](CHANGELOG.md) shows what is new.

2.0 is new: it is tested on every change, but few have used it for long on a real server. Try it beside what you have now.

## From 1.x

1.x was Telescope Lens, and needed Laravel Telescope. 2.0 is written from scratch, and there is no upgrade path: remove
`devsarto/telescope-lens`, then install this. The old code is on the
[`1.x` branch](https://github.com/devsarto/sarto-lens/tree/1.x).

## Security

See [SECURITY.md](SECURITY.md) for how to report a vulnerability.

## License

MIT. See [LICENSE](LICENSE).
