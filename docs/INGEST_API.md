# Ingest API (monitor mode)

A monitor receives errors and heartbeats from the applications it watches over HTTP.
Lens in agent mode is one such sender (see [`RESILIENCE_AND_MONITOR.md`](RESILIENCE_AND_MONITOR.md));
anything that speaks this API can be another — a queue worker in another language, a cron
script, a service you cannot install the package in.

The routes exist only when the monitor runs with `TELESCOPE_LENS_MODE=monitor`. They are
outside the dashboard: no session, no CSRF token, no `viewTelescope` gate.

| Method | Path | |
|---|---|---|
| `POST` | `/telescope-lens/ingest` | One to 100 events |
| `POST` | `/telescope-lens/heartbeat` | "This application is alive" |

The prefix follows `TELESCOPE_LENS_ROUTE_PREFIX`.

## Authentication

Every request carries the application's token:

```http
Authorization: Bearer 9f2c4e…
Content-Type: application/json
```

Tokens are set on the monitor, one per application, 16 characters or more:

```dotenv
TELESCOPE_LENS_MONITOR_APPS="shop:9f2c4e…,billing:4ab1…"
```

The token alone decides which application the data is filed under; an `app` field in the
payload is ignored. Keep tokens on servers: they are secrets, not for a browser.

## `POST /ingest`

```json
{
  "environment": "production",
  "events": [
    {
      "id": "0b8f6c1e-6a52-4f0e-9d3c-3f0c2a7b9e11",
      "fingerprint": "5d41402abc4b2a76b9719d911017c592aaf4b1c3",
      "class": "App\\Exceptions\\PaymentFailed",
      "message": "Card was declined",
      "type": "exception",
      "level": "error",
      "handled": false,
      "occurred_at": "2026-12-18T10:42:07Z",
      "file": "app/Services/PaymentService.php",
      "line": 145,
      "culprit": "POST /checkout",
      "release": "v2.4.1",
      "hostname": "web-2",
      "user_key": "user:42",
      "frames": [
        { "file": "app/Services/PaymentService.php", "line": 145, "in_app": true, "symbol": "App\\Services\\PaymentService->charge" }
      ],
      "line_preview": { "144": "if ($response->failed()) {", "145": "    throw new PaymentFailed($response->reason());", "146": "}" },
      "chain": [
        { "class": "GuzzleHttp\\Exception\\ClientException", "message": "402 Payment Required", "file": "vendor/…/Client.php", "line": 113 }
      ],
      "request": { "method": "POST", "uri": "/checkout", "status": 500, "action": "CheckoutController@store", "user_agent": "Mozilla/5.0 …" },
      "tags": { "tenant": "acme", "plan": "pro" },
      "context": { "order_id": 62941 },
      "breadcrumbs": [
        { "t": 1766054526, "type": "query", "message": "select * from orders where id = ?" }
      ]
    }
  ]
}
```

### Fields

Only `class` and `fingerprint` are required. Everything else is optional; unknown fields
are dropped, and every value is cut to the length below rather than refused.

| Field | Type | Limit | |
|---|---|---|---|
| `class` | string | 255 | **Required.** Exception class, or a name for a non-exception problem |
| `fingerprint` | string | 40 hex | **Required.** SHA-1 that groups events into one issue: the same fingerprint, the same issue |
| `id` | string | 64 | Event id. Send one, and send it again on a retry: an id already seen is not counted twice |
| `message` | string | 2000 | |
| `type` | string | 20 | `exception` (default), `fatal`, `log`, `performance` |
| `level` | string | 20 | `fatal`, `critical`, `error` (default), `warning`, … |
| `handled` | bool | | `false` for an exception nothing caught |
| `occurred_at` | ISO 8601 | | More than 5 minutes ahead or 7 days back is replaced by the time of arrival |
| `environment` | string | 50 | Per event; defaults to the top-level `environment`, then `production` |
| `release` | string | 100 | Version or commit; drives regressions and "resolve in next release" |
| `file`, `line` | string, int | 500 | Where it was thrown |
| `culprit` | string | 255 | What was running: `POST /checkout`, `artisan orders:sync` |
| `hostname` | string | 150 | |
| `user_key` | string | 100 | Counts affected users. Send an opaque key, not an e-mail address |
| `frames` | array | 60 | `{file, line, in_app, symbol}`; frames without a file are dropped |
| `line_preview` | object | 30 lines | Source around the throw: line number → code (300 characters a line) |
| `chain` | array | 5 | Previous exceptions: `{class, message, file, line}` |
| `request` | object | | `{method, uri, status, action, user_agent}` (uri 500, user agent 200) |
| `tags` | object | 30 | Keys `[A-Za-z0-9_.-]`, 50 characters; values 150. Counted and filterable per issue |
| `context` | any JSON | 6 KB | Free-form, shown with the occurrence |
| `breadcrumbs` | array | last 50 | `{t, type, message, data}`: what happened before (message 300, data 500 bytes) |
| `entry_uuid`, `batch_id` | string | 36 | Telescope ids on the sender, when it has them |

Scrub secrets and personal data **before** sending: the monitor stores what it receives
(Lens agents do this themselves, see `privacy.redact_stored`).

### Responses

| Status | Body | |
|---|---|---|
| `202` | `{"accepted": 3, "rejected": 1}` | Recorded. `rejected` counts events without a valid `class` and `fingerprint` |
| `401` | `{"error": "Unknown token."}` | |
| `413` | `{"error": "Payload too large."}` | Over `monitor.max_payload_kb` (512 KB) |
| `422` | `{"error": "Send between 1 and 100 events in \"events\"."}` | |
| `429` | `{"error": "Too many events."}` | With `Retry-After` (seconds) |
| `503` | `{"error": "Storage is not available."}` | The monitor's database failed part-way |

Events are recorded before the `202` is sent; alerts go out on the monitor's queue.

### Retrying

Retry on `429` (after `Retry-After`), `503`, timeouts and connection errors, sending the
**same batch with the same event ids**: events recorded before a failure are recognised by
their id and not counted again. Do not retry `401`, `413` or `422`. Lens agents wait at
most 2 seconds, stop trying for 60 seconds after a failure, and keep events on disk
until the monitor takes them.

## `POST /heartbeat`

```json
{ "environment": "production", "release": "v2.4.1", "url": "https://shop.example.com" }
```

All fields optional. Answers `{"ok": true}`, or `401` / `413` / `429` / `503` as above.
An application with no heartbeat for `TELESCOPE_LENS_SILENT_AFTER` minutes (5) is marked
**silent** and an alert goes out; the next heartbeat marks it **up** again.
Send one a minute (Lens agents do, from the scheduler).

## Limits

| | Default | Setting |
|---|---|---|
| Events per application per minute | 600 | `telescope-lens.monitor.rate_limit` |
| Body size | 512 KB | `telescope-lens.monitor.max_payload_kb` |
| Events per request | 100 | |
| Wrong tokens per IP address | 30, then blocked for 5 minutes | |

The browser endpoint has its own limits, [below](#browser-limits).

## Example

```bash
curl -sS https://monitor.example.com/telescope-lens/ingest \
  -H "Authorization: Bearer $LENS_TOKEN" -H 'Content-Type: application/json' \
  -d '{"environment":"production","events":[{"id":"'"$(uuidgen)"'","class":"ImportFailed","message":"Feed returned 503","fingerprint":"'"$(printf 'ImportFailed:feed' | sha1sum | cut -c1-40)"'","level":"error","culprit":"cron import-feed"}]}'
```

## Browser errors: `POST /api/v1/ingest/errors`

For JavaScript running in a page. It has its own door, because a browser cannot keep a
secret: the **public key** only says which application a report is for, and the
**allowed origins** decide who may use it. (The key and the `Origin` header can be forged
by anything that is not a browser. They keep strangers' pages from filing errors under
your application and let the limits below count them; they are not a login.)

The path is fixed and sits outside the dashboard prefix. It exists in every mode: on a
monitor, in standalone mode, and answers `401` on an agent, whose browsers report to the monitor.

### Setup

Standalone (or the monitor's own application):

```dotenv
TELESCOPE_LENS_BROWSER_KEY=lens_pk_0123456789abcdef   # 16+ characters, safe to print in a page
TELESCOPE_LENS_BROWSER_ORIGINS=https://shop.example.com,https://*.shop.example.com
```

On a monitor, per application (the `name:token` variable cannot carry these):

```php
'monitor' => ['apps' => [
    'shop' => [
        'token'           => env('LENS_TOKEN_SHOP'),          // servers only
        'public_key'      => 'lens_pk_0123456789abcdef',      // browsers
        'allowed_origins' => ['https://shop.example.com', 'https://*.shop.example.com'],
    ],
]],
```

A public key equal to the token is ignored. The key does not work as a bearer token on
`/ingest` or `/heartbeat`. With no `allowed_origins`, every origin is refused.
`https://*.example.com` matches subdomains, not `example.com`; scheme and port must match.

An **agent** prints the key its monitor gave this application and posts there:
`TELESCOPE_LENS_BROWSER_KEY=…` and `TELESCOPE_LENS_BROWSER_ENDPOINT=https://monitor.example.com/api/v1/ingest/errors`.

In the layout, before `</head>`:

```blade
@lensErrors            {{-- or @lensErrors($nonce) under a Content-Security-Policy --}}
```

It prints the public key, a request id and a ~8 KB dependency-free script. The script is
also in `resources/browser/lens.js` if you would rather bundle it (set `window.__LENS__`
to `{key, endpoint, requestId, release, environment}` first). Without a key it prints nothing.

### What the script does

- Reports `error` (what `window.onerror` sees, without taking the handler away from the
  page), `unhandledrejection`, and Inertia's failure events: `inertia:invalid` /
  `inertia:exception` (v1, v2) and `inertia:httpException` / `inertia:networkError` (v3).
  Validation errors are not reported.
- **Vue:** Vue catches errors thrown in components and only logs them, so install the plugin:
  `createApp(…).use(plugin).use(window.Lens.vue)` (with `window.Lens?.vue` when the key may be unset).
  It reports the error, then runs the `errorHandler` you set before it, or logs it as Vue would.
- `Lens.captureException(error)` and `Lens.captureMessage(text)` for errors you catch yourself.
- Sends at most 10 events per page load, and an identical error once.
- Never reports its own failures, and never reads the page, forms, storage or cookies.
- Cleans before sending: page and stack URLs become paths (no host, query string, fragment
  or credentials; segments that look like ids, UUIDs, e-mail addresses or tokens become
  `:id`), and messages lose bearer tokens, JWTs, `token=`/`password=`-style values, e-mail
  addresses, card numbers and long hex strings. The server does the same again.

### Linking to the backend request

`@lensErrors` makes one id per request and tags that request's Telescope entry
`lens-req:<id>`. The browser sends it back with each error, and the job that records the
error finds the entry, so the issue's occurrence opens the request's timeline: queries,
exceptions, jobs and spans of the page that was loading. Telescope stores a request after
the response is sent, so a job that does not find it waits 10 seconds, up to twice, then
records the error without the link. The link needs Telescope's entries on the machine that
records the error, so it does not work for an agent's browsers. The id belongs to the page
load: later XHR or Inertia visits are not linked.

### Request

The key goes in the query string and the body is plain text (`Content-Type: text/plain`),
so that a browser sends it without a preflight request. `OPTIONS` is answered for clients that do preflight.

```http
POST /api/v1/ingest/errors?key=lens_pk_0123456789abcdef
Origin: https://shop.example.com
Content-Type: text/plain

{"environment":"production","release":"v2.4.1","events":[{
  "id": "0b8f6c1e-6a52-4f0e-9d3c-3f0c2a7b9e11",
  "type": "TypeError",
  "message": "Cannot read properties of undefined (reading 'total')",
  "source": "onerror",
  "page": "/checkout",
  "request_id": "3f2a9c1e-7b1d-4c0e-9a55-0f6a3c9d1e22",
  "occurred_at": "2026-12-18T10:42:07Z",
  "frames": [{ "file": "/assets/app.3f9c1a7b.js", "line": 10, "fn": "pay" }]
}]}
```

| Field | Limit | |
|---|---|---|
| `events` | 1–20 | |
| `type` | 100 | Error class name: `TypeError`, `InertiaResponseError`, … Default `Error` |
| `message` | 1000 | Scrubbed on arrival |
| `source` | | `onerror`, `unhandledrejection`, `inertia`, `vue`, `manual` |
| `page` | 300 | URL or path of the page; stored as a path |
| `frames` | 30 | `{file, line, fn}`; files stored as paths |
| `request_id` | uuid | From `@lensErrors`. Anything else is dropped |
| `id` | 64 | Send it again on a retry: an id already seen is not counted twice |
| `environment`, `release` | 50, 100 | Per request |

There is no `fingerprint`: the server makes one from the type, the message with its
numbers and ids removed, and the top frame's file without its content hash
(`app.3f9c1a7b.js` and `app.9d8e7f6a.js` are one file), so one bug is one issue across deploys.

| Status | |
|---|---|
| `202` `{"accepted": 1, "rejected": 0}` | Checked and queued; recorded by a queue worker, with alerts |
| `401` | Unknown key |
| `403` | Origin missing, `null`, or not listed |
| `413` | Over `monitor.max_payload_kb` |
| `422` | Not 1–20 events in `events` |
| `429` | Over a limit; `Retry-After` in seconds |

Answers to an allowed origin carry `Access-Control-Allow-Origin` for that origin. Laravel's
default CORS configuration covers `api/*` and answers `*` before the package can; the
origin list is enforced on the server either way.

Events are recorded by `RecordBrowserEventsJob` on the queue (`telescope-lens.queue`,
`event_queue`). With the `sync` driver they are recorded before the `202`; run a worker in production.

### Browser limits

| | Default | Setting |
|---|---|---|
| Requests per IP address per minute | 60 (wrong keys and origins count double) | `telescope-lens.browser.rate_limit_ip` |
| Events per key per minute | 600, a bucket of its own | `telescope-lens.browser.rate_limit_key` |
| Body size | 512 KB | `telescope-lens.monitor.max_payload_kb` |
| Events per request | 20 | `telescope-lens.browser.max_events` |
