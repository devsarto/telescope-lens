# Privacy

Everything stays on your server. Lens sends data out only through the connections and the backup that you set up yourself.

## Recorded by default

Requests, jobs, commands and scheduled tasks, with their statements, log lines, calls and cache keys. Errors, with 20 lines of
the code around them. Input is recorded with passwords, tokens, cookies and card numbers masked.

Not recorded: headers that can identify someone, IP addresses, sessions, and the values in queries, cache, mails and jobs.

> [!NOTE]
> Masking goes by names and shapes. A secret in a field with a harmless name, or written in your code like any other word, can
> be missed.

## Record more

Name what you need in `.env`. `all` is meant for your laptop.

```ini
LENS_SEND=query_values,jobs
```

| Name | Adds |
|---|---|
| `headers` | All headers of a request and its answer |
| `ip` | The visitor's address |
| `session` | What is in the session |
| `responses` | The answer, when it is JSON or text |
| `query_values` | Values in statements |
| `cache_values` | Values in the cache, and what was sent to Redis |
| `mails` | Subject, addresses and text |
| `events`, `jobs` | What an event or a job carries |
| `models` | What was written to a model |
| `calls` | Headers and bodies of calls to other services |

These are shown only on the page of that request or job. They are never in an issue, an alert, a task or an assistant's answer.

## Record less

| | |
|---|---|
| `LENS_CODE=false` | No lines of code |
| `LENS_CACHE_KEYS=false` | No names of cache keys |
| `LENS_COUNT_GUESTS=false` | Do not count visitors without a login. They are counted by a hash, never by address |
| `LENS_IGNORE_PATHS=up,admin/*` | Nothing about these paths |

## How long

Requests and errors: 48 hours, or as `LENS_KEEP_HOURS` says. Issues and the numbers of each hour stay.
