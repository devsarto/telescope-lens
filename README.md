# Telescope Lens

Error tracking and monitoring for Laravel, on your own server.

**Version 2.0 is being built on this branch. It is not usable yet.**

## Using it today

The released 1.x versions still install:

```bash
composer require devsarto/telescope-lens:^1.3
```

Their code and documentation are on the [`1.x` branch](https://github.com/devsarto/telescope-lens/tree/1.x).

## What 2.0 will be

2.0 is written from scratch and replaces 1.x. There is no upgrade path from 1.x. The plan:

- **Nothing in your application's database.** No tables and no migrations. Lens keeps its data in its own file.
- **No Laravel Telescope.** Lens records what it needs by itself.
- **Your application comes first.** A request only adds one message to a local file. A separate
  program, written in Go for Linux, does the rest at low priority and with limits on memory and disk.
- **Installed with Composer**, plus one artisan command that fetches the program.
- **Laravel first:** errors, requests, jobs, commands and scheduled tasks, with alerts to the
  services your team uses. Browser errors come after that.

This is a plan, not a list of what works. The [changelog](CHANGELOG.md) shows what is done.

## Security

See [SECURITY.md](SECURITY.md) for how to report a vulnerability.

## License

MIT. See [LICENSE](LICENSE).
