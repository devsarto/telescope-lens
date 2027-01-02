<?php

return [
    // Off, Lens listens to nothing. In automated tests it is off unless you turn it on: their errors are made on purpose.
    'enabled' => env('LENS_ENABLED', env('APP_ENV') !== 'testing'),

    // The folder messages are written to, and the Lens program reads from. When the application runs as two users, such as
    // "deploy" and "www-data", both can write here only if the folder this one is made in, by default storage, has a
    // group they share and that group can write to it. A PHP with threads, such as FrankenPHP, also needs a umask that
    // lets the group write: 0002. Root writes as the owner of the folder. With threads or without the posix extension it
    // cannot, and writes only where nobody but root can change anything: run it as the owner instead.
    'inbox' => env('LENS_INBOX') ?: storage_path('lens/inbox'),

    // A name for the version, such as "1.4.0". The Git commit is sent beside it: Lens takes it from .git, which the web
    // server's user must be able to read, or where there is no .git from a file REVISION in the folder of the application,
    // with the whole hash. When a deploy or an image has no .git, write that file. The whole hash can be here too, but
    // schedule:work hands the one it started with to each command, also after a deploy.
    //
    // With opcache.validate_timestamps=0 the old code runs until PHP is reloaded. After "git pull" in the same folder,
    // messages have no commit until then. They never have one when PHP cannot be asked when it started, because of
    // opcache.restrict_api or disable_functions. A REVISION file does not show this: change it only in a new folder, or
    // reload at once.
    'release' => env('LENS_RELEASE'),

    // The lines around the place in your code where an error happened go with it. Secrets in them are masked as in any text.
    'code' => env('LENS_CODE', true),

    // Lines that your code writes to the log at these levels become issues too, with the place they were written at. Empty
    // means none. One that has an exception with it does not: the exception is the issue.
    'log_levels' => array_filter(array_map('trim', explode(',', (string) env('LENS_LOG_LEVELS', 'error,critical,alert,emergency')))),

    // The last keys that were used in the cache and in Redis go with each request and job, without their values. Addresses and tokens in
    // them are masked as in any text. Turn this off when your keys have something else in them that nobody should read.
    'cache_keys' => env('LENS_CACHE_KEYS', true),

    // What Lens sends says nothing about a person, as far as it can know. More of it helps to find a mistake, but can be personal, so
    // you choose it, with a comma between: "query_values,jobs", or "all". It is on the page of a request or job as long as
    // that is kept, and never in an alert, in a task, or in what an assistant gets over MCP. Passwords, tokens and
    // cookies are masked in all of it, as far as their names or their shapes say what they are.
    //
    //   headers       all headers of a request and its answer, not only the harmless ones
    //   ip            the address of the visitor
    //   session       what is in the session
    //   responses     what was answered, when it is JSON or text
    //   query_values  the values in statements
    //   cache_values  the values in the cache, and what was sent to Redis
    //   mails         subject, addresses and text
    //   events        what an event carries
    //   jobs          what a job was made with
    //   models        what was written in the columns of a model
    //   calls         headers and bodies of calls to other services
    'send' => array_filter(array_map('trim', explode(',', (string) env('LENS_SEND')))),

    // Visitors who are not signed in count as people that an error hits. What is sent for each is a hash of the IP address
    // with your APP_KEY, never the address.
    'count_guests' => env('LENS_COUNT_GUESTS', true),

    // Paths to send nothing about, with a comma between them: "up,admin/*". "up" is Laravel's health check.
    'ignore_paths' => array_filter(array_map('trim', explode(',', (string) env('LENS_IGNORE_PATHS', 'up')))),

    // Queued jobs and artisan commands, scheduled or not, that get no message of their own, in the same way:
    // "App\Jobs\Ping,telescope:*". Their errors are still sent. What runs without an end, such as queue:work, and what
    // every deploy runs, such as config:cache, is never recorded.
    'ignore_jobs' => array_filter(array_map('trim', explode(',', (string) env('LENS_IGNORE_JOBS')))),
    'ignore_commands' => array_filter(array_map('trim', explode(',', (string) env('LENS_IGNORE_COMMANDS')))),

    // Errors from browsers. On, lensd takes them from the pages of APP_URL, and @lensBrowser in a page sends them: see
    // docs/browser.md. After a change here run "php artisan lens:install", and "php artisan lens:browser" says what is missing.
    'browser' => env('LENS_BROWSER', false),

    // Pages of other domains that may send too, with a comma between them: "https://app.example.com".
    'browser_origins' => env('LENS_BROWSER_ORIGINS'),

    // Other domains that the pages call, and whose requests are linked to the errors: "https://api.example.com". Each must
    // allow the headers sentry-trace and baggage in its CORS, as Laravel does by itself, or those calls fail.
    'browser_apis' => env('LENS_BROWSER_APIS'),

    // Where lensd takes them: 127.0.0.1:4890. Another application on this server needs another port: 127.0.0.1:4891.
    'browser_address' => env('LENS_BROWSER_ADDRESS'),

    // The rest is for the Lens program, lensd. After a change, run "php artisan lens:install" again: it restarts lensd.
    // Empty means what is said here.

    // Its database: lens.sqlite, in the folder the inbox is in.
    'database' => env('LENS_DATABASE'),

    // Where lens:install puts the program: beside the database. Elsewhere when programs cannot run on that disk.
    'program' => env('LENS_PROGRAM'),

    // Its status page is on http://127.0.0.1:4870/status. A second application on this server needs another port.
    'port' => env('LENS_PORT'),

    // Its dashboard is on http://127.0.0.1:4880, and "off" turns it off. Another application on this server needs another
    // port: 127.0.0.1:4881. To open it from elsewhere, leave it on 127.0.0.1 and let nginx or Caddy pass it on, with HTTPS.
    'web_address' => env('LENS_WEB_ADDRESS'),

    // Where people open the dashboard, such as https://lens.example.com. Alerts link to it, and have no links without it.
    'web_url' => env('LENS_WEB_URL'),

    // Where people read the code: https://github.com/acme/shop, or the same of GitLab or Bitbucket. An issue then links to its
    // commits and lines. Empty: as the remote "origin" in .git says, when that is there.
    'repository' => env('LENS_REPOSITORY'),

    // The memory it tries to stay under: 64 MB.
    'memory_mb' => env('LENS_MEMORY_MB'),

    // How long requests and errors are kept: 48 hours. The issues made of the errors stay.
    'keep_hours' => env('LENS_KEEP_HOURS'),
];
