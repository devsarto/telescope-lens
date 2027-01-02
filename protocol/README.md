# The message format, version 1

One message describes one piece of work: a request, a job, a command, a cron run, or an error that
happened outside of those. An SDK writes it, the core reads it. Neither side needs to know what
language or framework is on the other side.

- A message is one JSON object on one line, in UTF-8, ended by a newline.
- A line is at most 1,048,576 bytes (1 MiB), the newline not counted.
- Field names are case-sensitive, and a name appears once in an object.
- Leave out a field that has no value. `null` counts as left out, so a required field that is `null`
  is missing.
- The core ignores fields it does not know, so new ones can be added to version 1. A change in the
  meaning of an existing field needs a new version.
- A message that breaks a rule on this page is refused as a whole, with one exception: `queries`,
  `timeline`, `input`, `facts` and `cause` are only details, see "Dropped details". The SDK must follow every rule
  all the same, and cut long values and long lists before it sends.
- The SDK masks passwords, tokens and personal data. The core stores what it gets.

All lengths are in bytes of UTF-8 text, before JSON escaping. Never cut inside a character.

## When a message is too long for one line

A message can keep to every limit below and still be longer than 1 MiB. The SDK then leaves out, in
this order, until it fits:

1. `more` of the message
2. `timeline`
3. `queries`
4. `input`
5. the `errors` after the first

It sets `details_dropped` to `true` when it did any of these. What is left always fits: one error with
every value at its limit and every character escaped is under 1 MiB.

## Dropped details

The core never loses an error because of a bad detail:

- If anything in `queries` or `timeline` breaks a rule, the core drops both and keeps the rest.
- If `input` is not an object, is too long or is nested too deep, the core drops it and keeps the rest.
- If anything in `facts` breaks a rule, the core drops all of them and keeps the rest.
- If the first error has `cause`, the core takes that mark away.

Each sets `details_dropped` on what is stored.

Some mistakes make the message unreadable, and still refuse all of it, in these fields too:

- a wrong JSON type, such as text where a number belongs (only `input`, `facts` and what is in them may be of another type)
- a number that does not fit its type, such as an `n` of 9223372036854775808 or an `ms` of 1e999
- the same name twice in one object, inside `input` and `facts` too
- JSON nested more than 10,000 levels deep

## Message

| Field | Type | Required | Limit | Meaning |
|---|---|---|---|---|
| `v` | integer | yes | `1` | Version of this format. Any other value is invalid |
| `id` | string | yes | 32 characters, `0-9a-f` | Unique for each message |
| `kind` | string | yes | see below | `request`, `job`, `command`, `cron` or `error`. Any other value is invalid |
| `time` | integer | yes | 13 digits | When the work began, in unix milliseconds. For `error`: when it happened |
| `trace` | string | no | 32 characters, `0-9a-f`, not all zeros | Shared by everything one action caused, in the browser and on the server. The trace id of a W3C `traceparent` header |
| `app` | object | yes | | The application, see below |
| `name` | string | yes, except for `error` | 200 | What ran: `GET /orders/{id}`, a job's name, a command's name. The pattern, not the values, because messages are counted by it |
| `path` | string | no | 1,000 | The actual path, such as `/orders/7`. Never the query string, which can hold secrets |
| `outcome` | string | yes, except for `error` | `ok`, `failed`, `skipped` | Whether the work succeeded. A request fails when its status is 500 or more. `skipped` is only for a `job` or `cron` that was due and did not run; its `ms` is 0 |
| `status` | integer | for `request` | 100 to 599 | The HTTP status |
| `ms` | number | yes, except for `error` | 0 to 31,536,000,000 (a year) | How long it took, in milliseconds |
| `user` | string | no | 200 | Id of the signed-in user. For somebody who is not signed in `guest:` and something that is the same for all requests of that visitor, but is not the address |
| `input` | object | no | 16,384 as JSON, as it is written in the message, and 20 levels deep: `{"a":{"b":1}}` has 2 | What was sent to the application, already masked. Leave it out when empty: an empty list `[]` is not an object |
| `more` | object | no | 65,536 as JSON, and 20 levels deep | What the application chose to send besides. See below |
| `facts` | object | no | 20 facts | A few more things that are known of the work, see below |
| `errors` | list | for `error`, at least one | 10 | See below |
| `queries` | list | no | 200 | See below |
| `timeline` | list | no | 500 | See below |
| `details_dropped` | boolean | no | | `true` when `timeline`, `queries`, `input` or some of the `errors` were left out because they did not fit |

`outcome`, `status` and `ms` have no meaning for `error`, and `status` has none outside `request`.
Do not send them there; the core does not use them.

An error during a request, job, command or cron run goes in the `errors` of that message. The kind
`error` is for one that belongs to none of them, such as an error in a browser.

## `app`

| Field | Type | Required | Limit | Meaning |
|---|---|---|---|---|
| `release` | string | no | 200 | Version of the application that is running: the name it was given, or else its Git commit |
| `commit` | string | no | 40 or 64 characters, `0-9a-f` | The whole hash of the Git commit that is running, when `release` is another name |
| `environment` | string | no | 100 | Such as `production` |
| `host` | string | no | 100 | The name of the server it ran on |
| `language` | string | no | 100 | What it is written in, with the version: `PHP 8.5` |
| `framework` | string | no | 100 | And with which framework: `Laravel 12.56` |
| `sdk` | object | yes | | What wrote the message |
| `sdk.name` | string | yes | 100 | |
| `sdk.version` | string | yes | 100 | |

With its commit an error leads to the code that ran, and a name such as `1.4.0` does not say which one that is. So an
SDK that knows both sends both. When `release` is a whole hash itself, `commit` is left out. Both are of the code that the
process runs, which after a deploy can be older than what is on the disk.

## `facts`

One flat object: `{"queue":"mails","attempt":2,"max_tries":3}`. The core needs none of the names, but counts jobs by those of a
job: `queue`, `connection`, `attempt`, `wait_ms` (how long the first attempt was in the queue), `released` (`true`: it is tried
again) and `timed_out` (`true`: it was stopped for its time). A request can have its `action`, the code that
answers it, `memory_mb`, the most memory that the process had during it, and
`browser` and `os`, the families of what sent it: `Firefox`, `Linux`. The core keeps the facts of a
request, a job, a command and a cron run, and its page lists them in this order, those of the cache together in one line.
An `error` has no page of its own, so its facts are not kept.

| Part | Type | Limit | Meaning |
|---|---|---|---|
| name | string | 1 to 50 | In small letters, with `_` between words: `exit_code` |
| value | string, number or boolean | 200, for a number as it is written | The SDK masks it in the same way as `input` |

What the message says elsewhere is not a fact: no outcome, no user. Nor is what happened during the work: that belongs in
`timeline`. What can happen hundreds of times and says little each time is a number here too: `cache_hits`. Then
`timeline` has only the last of them, and that alone does not set `details_dropped`.

## `more`

What can be about a person, and is sent only because the application asked for it. An SDK sends none of it by default, except
headers that say nothing about a person, and masks the secrets in it. The core shows it on the page of the message, and nowhere
else: not in an issue, an alert, a task, or what an assistant or a provider of AI gets.

The page has a place for these names. Others are kept, but not shown.

| In | Names |
|---|---|
| the message | `headers`, `ip_address`, `session`, `response_headers`, `response` |
| a step `query` | `bindings`, a list |
| `cache` and `redis` | `value`; `parameters`, a list |
| `event` and `job` | `payload`; `data` |
| `model` | `changes`: the columns and what was written |
| `mail` | `subject`, `from`, `to`, `cc`, `bcc`, `html` |
| `http` | `request_headers`, `payload`, `response_headers`, `response` |

What is too large or too deep is dropped by itself, with `details_dropped`: the step stays.

## `errors`

| Field | Type | Required | Limit | Meaning |
|---|---|---|---|---|
| `class` | string | yes | 300 | Type of the error. `log.` and a level, such as `log.error`, is a line that the application wrote to its log: an issue too, but never why the work failed. Send those after the other errors |
| `message` | string | no | 2,000 | |
| `frames` | list | no | 100 | The call stack. The first frame is where the error was thrown, the last is the outermost caller |
| `cause` | boolean | no | | `true` when this error led to the one before it in the list, such as a lost connection that was caught and thrown again as another error. Both are then shown as one problem. Never on the first error |

Each frame:

| Field | Type | Required | Limit | Meaning |
|---|---|---|---|---|
| `file` | string | no | 1,000 | Path from the application's folder, or a URL in a browser. Left out for a function that is built into the language |
| `line` | integer | no | 0 to 1,000,000,000 | 0 or left out: not known |
| `column` | integer | no | 0 to 1,000,000,000 | 0 or left out: not known |
| `function` | string | no | 300 | |
| `in_app` | boolean | no | | `true` for the application's own code, `false` or left out for a library. Only the SDK can know this: the core never guesses it from a path, except when a source map says which file a place in a browser's script came from |
| `code` | string | no | 4,000 | The lines around `line`, with a newline between them, for the first frame with `in_app`. The SDK masks them like any text |
| `code_from` | integer | with `code` | 1 to 1,000,000,000 | The number of the first of these lines |

For a script of a browser a source map gives `code` and `code_from`. It also gives `no_map` in what the core stores. A message
cannot have that one: it is dropped.

Errors are grouped by `class`, by `file` and `function` of the first frame with `in_app` (or else the first frame),
and by `message` without its values. So `class` and `function` must be the same each time: when a language puts a file, a line or a hash
into the name of a class or function that has none of its own, the SDK takes it out, and `{closure}` is left.

## `queries`

One entry for each different statement, not for each time it ran.

| Field | Type | Required | Limit | Meaning |
|---|---|---|---|---|
| `sql` | string | yes | 2,000 | The statement with placeholders, never with values |
| `n` | integer | yes | 1 to 1,000,000,000 | Times it ran |
| `ms` | number | no | 0 to 31,536,000,000 | Total time of all runs. Left out: 0 |
| `file` | string | no | 1,000 | Where the application's own code ran it, from its folder on: `app/Models/Order.php`. When it ran in more than one place, one of them |
| `line` | integer | no | 0 to 1,000,000,000 | In `file`. Left out: not known |
| `connection` | string | no | 200 | The name the application has for the database |

## `timeline`

What happened during the work, in order.

| Field | Type | Required | Limit | Meaning |
|---|---|---|---|---|
| `type` | string | yes | 50 | `query`, `error`, `log` or `http`. Another type, such as `mail`, is allowed and is shown by its `text` |
| `at` | number | no | -31,536,000,000 to 31,536,000,000 | Milliseconds since `time`. Left out: 0. Can be a little below 0 when the clock was corrected |
| `ms` | number | no | 0 to 31,536,000,000 | How long it took. Left out: 0 |
| `ref` | integer | for `query` and `error` | a place in the list | Which entry of `queries` or `errors` this is. The first is 0 |
| `text` | string | no | 1,000 | What to show for the other types: `warning: stock is low`, `GET https://api.example.com/rates 200`, `hit settings:shop`, `App\Events\OrderPaid to App\Listeners\Notify@handle (queued)`, `App\Notifications\Paid via mail to 3 receivers`, `App\Jobs\SendInvoice, queued on mails`, `updated App\Models\Order 7 (status, total)`, `denied update on App\Models\Order 7`, `get stock:7` |

A step can have `more`, an object of at most 16,384 bytes as JSON.

`ref` keeps messages small: a statement that ran 50 times is written once.

## Examples

Every program that reads or writes this format is tested with these files. Each file in the folders holds one
message, as it would be in the inbox.

- `valid/`: must be accepted. `highest-limits` and `lowest-limits` have every value at its limit.
- `invalid/`: must be refused. The name of the file says what is wrong with it.
- `repaired/`: accepted without the bad detail, with `details_dropped` set. An SDK must not send these.

`masking.json` is for masking: `text` must become `masked`. The PHP SDK masks what an application sends, and
the core what a browser sends, which nobody masked before. They follow the same rules; where the core differs
on purpose, `core` has its result and `why` the reason. A new rule needs an example here, and code in both.

Some things have no file, because they would be very large. A test makes them itself: a line of 1 MiB
and one byte more, one error with every value at its limit and escaped, and `more` over its limit.
