# Changelog

## [2.0.0] - 2027-01-02

2.0 is written from scratch, and its name is Sarto Lens. 1.x was Telescope Lens. [The guide](docs/server.md) says how to install it.

### Added

- The Laravel SDK records requests, errors, jobs, commands and scheduled tasks, on Laravel 11, 12 and 13.
- Sent mails and notifications are in the timeline, and how often the cache was used is among the facts.
- `lensd` stores them in a file of its own, and shows them on a dashboard with a login. It opens with
  Explore, where each row says whether it failed and why. Issues, Releases, Performance, Jobs, HTTP, Queries and Alerts are
  the screens of 1.x, in light and dark. Issues can be assigned, snoozed,
  commented on, resolved for the next release, merged and split, and a button writes a failing Pest test.
- The Laravel SDK sends the lines of source around an error, with secrets masked (`LENS_CODE=false` turns that off), the name
  of the server, the controller, how long a job waited, and whether it was released or timed out.
- The dashboard has a page to set up alerts about new issues by Slack, mail or a webhook; `lensd connection` does too. With `LENS_WEB_URL` they have links.
- Each connection can hear of new issues, of those that came back or of both, from chosen environments, and have quiet
  hours and a daily summary. An issue that began or came back on staging is told when it reaches a chosen environment
  such as production. When a mail server refuses one of several receivers, Lens says which one.
- A button on the page of an issue creates a task in Jira Cloud or ClickUp, once for each issue, and a link to the task
  takes its place.
- The page of an issue says with which commit it likely began and what ran before, and links to the commits and to who last
  changed its lines on GitHub, GitLab or Bitbucket.
- The timeline of a request, job or command shows when each query, call and other step began, and how long it took.
  The list of releases links to the commit of each and to what changed.
- `php artisan lens:install`, `lens:start` and `lens:user` install, run and open it. They say when the port of the
  dashboard is taken.
- `lensd backup` puts a compressed, encrypted copy of everything in a storage that speaks S3, while lensd runs, and
  `lensd restore` brings a lost server back with it.
- The dashboard has a page to set that up. Then a copy is made each night, and old ones are deleted after a new one was
  checked. A restored server waits until somebody has said where its copies go. Slack, mail and webhooks are told when
  no backup is made any more, and when it works again.
- Errors from browsers, off until `LENS_BROWSER=true`. `@lensBrowserScript` or `@lensBrowser` puts Sentry's open-source SDK on
  a page, from your own domain, and `php artisan lens:browser` says what is missing and makes a page that sends a test
  error. [The guide](docs/browser.md).
- `lensd maps` takes the source maps of a build, and errors from browsers then show the real file, line and function, and
  stay one issue over several builds.
- `php artisan lens:mcp` answers an AI assistant in an editor over the Model Context Protocol: issues with their stack and
  commit, single requests and jobs with their timeline, and what costs most. It opens no port and only reads, unless it is
  started with `--allow-resolve`. [The guide](docs/mcp.md).
- Lens notes when each commit began to run in each environment. Your assistant can ask which commit an issue began or came
  back with and which ran before it, and gets the Git commands that show who last changed these lines, and what was there
  before. Issues from before this update do not have it.
- [A guide](docs/server.md) for a laptop and a server.
- Secrets that code gives to a function are masked too: `env('DB_PASSWORD', '…')`, `define(…)`, `withToken('…')`, `withBasicAuth(…)`.
- `lens:install` tells names in `LENS_SEND` that do not exist.
- The licences of everything that is in `lensd` are in it, at `/app/NOTICE.txt`.

### Removed

- All 1.x code. It stays on the [`1.x` branch](https://github.com/devsarto/sarto-lens/tree/1.x).

## 1.x

See the [1.x changelog](https://github.com/devsarto/sarto-lens/blob/1.x/CHANGELOG.md).
