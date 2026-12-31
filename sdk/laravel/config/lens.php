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

    // Paths to send nothing about, with a comma between them: "up,admin/*". "up" is Laravel's health check.
    'ignore_paths' => array_filter(array_map('trim', explode(',', (string) env('LENS_IGNORE_PATHS', 'up')))),
];
