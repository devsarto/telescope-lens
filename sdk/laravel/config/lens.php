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

    // The version that runs: a name such as "1.4.0", or a Git commit. Empty, Lens takes the commit from .git or from a file
    // REVISION in the folder of the application. Set it, to the whole hash, when neither is there, as in most images.
    'release' => env('LENS_RELEASE'),

    // Paths to send nothing about, with a comma between them: "up,admin/*". "up" is Laravel's health check.
    'ignore_paths' => array_filter(array_map('trim', explode(',', (string) env('LENS_IGNORE_PATHS', 'up')))),

    // Queued jobs and artisan commands, scheduled or not, that get no message of their own, in the same way:
    // "App\Jobs\Ping,telescope:*". Their errors are still sent. What runs without an end, such as queue:work, and what
    // every deploy runs, such as config:cache, is never recorded.
    'ignore_jobs' => array_filter(array_map('trim', explode(',', (string) env('LENS_IGNORE_JOBS')))),
    'ignore_commands' => array_filter(array_map('trim', explode(',', (string) env('LENS_IGNORE_COMMANDS')))),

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

    // The memory it tries to stay under: 64 MB.
    'memory_mb' => env('LENS_MEMORY_MB'),

    // How long requests and errors are kept: 48 hours. The issues made of the errors stay.
    'keep_hours' => env('LENS_KEEP_HOURS'),
];
