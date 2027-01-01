<?php

// The server that InstallTest takes the program from: php -S 127.0.0.1:port downloads.php

$program = file_get_contents(getenv('PROGRAM'));
match ($_SERVER['REQUEST_URI']) {
    '/right'   => print $program,
    '/moved'   => header('Location: /right', true, 302),   // as GitHub does
    '/changed' => print $program . "\n",
    '/broken'  => header('Content-Length: ' . strlen($program) + 1000) ?? print $program,
    default    => http_response_code(404),
};
