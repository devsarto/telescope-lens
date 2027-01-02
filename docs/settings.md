# Settings

Put them in `.env`. After a change:

```bash
php artisan config:cache      # only if you use this cache
php artisan lens:install      # restarts lensd when it has to
```

## Basics

| Setting | Default | What it changes | Example |
|---|---|---|---|
| `LENS_ENABLED` | on, off in tests | Turns everything on or off. | `false` |
| `LENS_RELEASE` | none | A name for the version. The commit is found by itself. | `1.4.0` |
| `LENS_REPOSITORY` | from .git | Where your code can be read. | `https://github.com/acme/shop` |
| `LENS_KEEP_HOURS` | 48 | How long requests and errors are kept. | `168` |
| `LENS_LOG_LEVELS` | error, critical, alert, emergency | Log lines of these levels become issues. | `critical,emergency` |

## What is recorded

| Setting | Default | What it changes | Example |
|---|---|---|---|
| `LENS_SEND` | nothing | What can be about a person: see [Privacy](privacy.md). | `headers,jobs` |
| `LENS_CODE` | true | Sends the lines of code around an error. | `false` |
| `LENS_CACHE_KEYS` | true | Names of the cache keys that were used. | `false` |
| `LENS_COUNT_GUESTS` | true | Counts visitors without a login, by a hash. | `false` |
| `LENS_IGNORE_PATHS` | up | Paths to record nothing about. | `up,admin/*` |
| `LENS_IGNORE_JOBS` | none | Jobs to leave out. Their errors still come. | `App\Jobs\Ping` |
| `LENS_IGNORE_COMMANDS` | none | Commands to leave out. | `inspire` |

## Dashboard

| Setting | Default | What it changes | Example |
|---|---|---|---|
| `LENS_WEB_ADDRESS` | 127.0.0.1:4880 | The dashboard. "off" turns it off. | `127.0.0.1:4881` |
| `LENS_WEB_URL` | none | Where you open it, for links in alerts. | `https://lens.example.com` |

## Errors from browsers

| Setting | Default | What it changes | Example |
|---|---|---|---|
| `LENS_BROWSER` | false | Errors from browsers. | `true` |
| `LENS_BROWSER_ORIGINS` | none | Pages on other domains that may send. | `https://app.example.com` |
| `LENS_BROWSER_APIS` | none | Other domains that your pages call. | `https://api.example.com` |
| `LENS_BROWSER_ADDRESS` | 127.0.0.1:4890 | Where browser errors are taken. | `127.0.0.1:4891` |

## The program

| Setting | Default | What it changes | Example |
|---|---|---|---|
| `LENS_PORT` | 4870 | The status page. | `4871` |
| `LENS_MEMORY_MB` | 64 | Memory to stay under. | `128` |
| `LENS_DATABASE` | storage/lens/lens.sqlite | The file with everything in it. | `/var/lib/lens/lens.sqlite` |
| `LENS_INBOX` | storage/lens/inbox | The folder messages are written to. | `/var/lib/lens/inbox` |
| `LENS_PROGRAM` | storage/lens/lensd | Where the program is put. | `/opt/lens/lensd` |
