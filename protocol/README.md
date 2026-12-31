# The message format, version 1

One message describes one piece of work: a request, a job, a command, a cron run, or an error that
happened outside of those. An SDK writes it, the core reads it. Neither side needs to know what
language or framework is on the other side.

- A message is one JSON object on one line, in UTF-8, ended by a newline.
- A line is at most 1,048,576 bytes (1 MiB), the newline not counted.
- Field names are case-sensitive, and a name appears once in an object.
- Leave out a field that has no value. Do not send `null`.
- The core ignores fields it does not know, so new ones can be added to version 1. A change in the
  meaning of an existing field needs a new version.
- A message that breaks a rule on this page is invalid as a whole: the core stores nothing of it.
  So the SDK cuts long values and long lists before it sends.
- The SDK masks passwords, tokens and personal data. The core stores what it gets.

All lengths are in bytes of UTF-8 text, before JSON escaping. Never cut inside a character.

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
| `outcome` | string | yes, except for `error` | `ok`, `failed` | Whether the work succeeded. A request fails when its status is 500 or more |
| `status` | integer | for `request` | 100 to 599 | The HTTP status |
| `ms` | number | yes, except for `error` | 0 or more | How long it took, in milliseconds |
| `user` | string | no | 200 | Id of the signed-in user |
| `errors` | list | for `error`, at least one | 10 | See below |
| `queries` | list | no | 200 | See below |
| `timeline` | list | no | 500 | See below |

`outcome`, `status` and `ms` have no meaning for `error`, and `status` has none outside `request`.
Do not send them there; the core does not use them.

An error during a request, job, command or cron run goes in the `errors` of that message. The kind
`error` is for one that belongs to none of them, such as an error in a browser.

## `app`

| Field | Type | Required | Limit | Meaning |
|---|---|---|---|---|
| `release` | string | no | 200 | Version of the application that is running |
| `environment` | string | no | 100 | Such as `production` |
| `sdk` | object | yes | | What wrote the message |
| `sdk.name` | string | yes | 100 | |
| `sdk.version` | string | yes | 100 | |

## `errors`

| Field | Type | Required | Limit | Meaning |
|---|---|---|---|---|
| `class` | string | yes | 300 | Type of the error |
| `message` | string | no | 2,000 | |
| `frames` | list | no | 100 | The call stack. The first frame is where the error was thrown, the last is the outermost caller |

Each frame:

| Field | Type | Required | Limit | Meaning |
|---|---|---|---|---|
| `file` | string | yes | 1,000 | Path from the application's folder, or a URL in a browser |
| `line` | integer | no | 0 or more | 0 or left out: not known |
| `column` | integer | no | 0 or more | 0 or left out: not known |
| `function` | string | no | 300 | |
| `in_app` | boolean | no | | `true` for the application's own code, `false` or left out for a library. Only the SDK can know this: the core never guesses it from a path |

## `queries`

One entry for each different statement, not for each time it ran.

| Field | Type | Required | Limit | Meaning |
|---|---|---|---|---|
| `sql` | string | yes | 2,000 | The statement with placeholders, never with values |
| `n` | integer | yes | 1 or more | Times it ran |
| `ms` | number | no | 0 or more | Total time of all runs. Left out: 0 |

## `timeline`

What happened during the work, in order.

| Field | Type | Required | Limit | Meaning |
|---|---|---|---|---|
| `type` | string | yes | 50 | `query`, `error`, `log` or `http`. Another type is allowed and is shown by its `text` |
| `at` | number | no | | Milliseconds since `time`. Left out: 0. Can be a little below 0 when the clock was corrected |
| `ms` | number | no | 0 or more | How long it took. Left out: 0 |
| `ref` | integer | for `query` and `error` | a place in the list | Which entry of `queries` or `errors` this is. The first is 0 |
| `text` | string | no | 1,000 | What to show for the other types: `warning: stock is low`, `GET https://api.example.com/rates 200` |

`ref` keeps messages small: a statement that ran 50 times is written once.

## Examples

Every program that reads or writes this format is tested with these files. Each holds one message,
as it would be in the inbox.

- `valid/`: must be accepted.
- `invalid/`: must be refused. The name of the file says what is wrong with it.

Line length is not in the examples: a test makes such a line itself.
