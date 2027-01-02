# Contributing

**Found a bug?** [Open an issue](https://github.com/devsarto/sarto-lens/issues/new/choose) with the version, what you did and
what happened. Leave out secrets and customer data. For a vulnerability, follow [SECURITY.md](SECURITY.md).

**Want to change something?** For more than a small fix, open an issue first, so that we agree on the idea.

| Folder | |
|---|---|
| `core` | `lensd`, in Go: stores, groups, alerts, dashboard |
| `sdk/php`, `sdk/laravel` | What runs in an application |
| `protocol` | The messages between the two |
| `docs` | The guides. [architecture.html](docs/architecture.html) shows each scenario with its files and functions |

```bash
composer install
vendor/bin/phpunit -c sdk/laravel/tests
(cd core && go test ./...)
python3 docs/check.py
```

A pull request needs a test for what it changes, and green checks. Three things do not change: no tables in the application's
database, no waiting for visitors, and no AI provider inside Lens.
