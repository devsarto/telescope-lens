# Telescope Lens

Error tracking and monitoring for Laravel, on your own server.

**Version 2.0 is being built on this branch. It is not usable yet.**

## Using it today

The released 1.x versions still install:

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

## What 2.0 will be

2.0 is written from scratch and replaces 1.x. There is no upgrade path from 1.x. The plan:

- **Nothing in your application's database.** No tables and no migrations. Lens keeps its data in its own file.
- **No Laravel Telescope.** Lens records what it needs by itself.
- **Your application comes first.** A request only adds one message to a local file. A separate
  program, written in Go for Linux, does the rest at low priority and with limits on memory and disk.
- **Installed with Composer**, plus one artisan command that fetches the program.
- **Laravel first:** errors, requests, jobs, commands and scheduled tasks, with alerts to the
  services your team uses. Browser errors come after that.

If you use `php artisan config:cache`, run it again after you install Lens or change a `LENS_` setting. Laravel does
not read `.env` while that cache is there.

This is a plan, not a list of what works. The [changelog](CHANGELOG.md) shows what is done.

## Security

See [SECURITY.md](SECURITY.md) for how to report a vulnerability.

## License

MIT. See [LICENSE](LICENSE).
