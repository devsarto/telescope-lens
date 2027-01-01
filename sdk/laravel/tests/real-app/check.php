<?php

// Looks at what run.sh made the application send: check.php inbox.ndjson

$messages = [];
foreach (array_filter(explode("\n", file_get_contents($argv[1]))) as $line) {
    $m = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
    $messages[$m['path'] ?? $m['kind']] = $m;
}
$failed = 0;
$same   = static function (string $what, mixed $expected, mixed $actual) use (&$failed): void {
    $isSame = $expected === $actual;
    $failed += $isSame ? 0 : 1;
    echo $isSame ? "ok    {$what}\n" : "WRONG {$what}: " . json_encode($actual) . ', not ' . json_encode($expected) . "\n";
};
$get   = static fn (string $path): array => $messages[$path] ?? [];
$first = static function (array $m): array {   // the first frame of the application itself, in the error that began it
    $error = end($m['errors']);

    return array_values(array_filter($error['frames'] ?? [], static fn (array $frame): bool => $frame['in_app'] ?? false))[0] ?? [];
};

foreach ([
    '/lens/normal/7'   => ['GET /lens/normal/{id}', 200, 'ok'],
    '/lens/error'      => ['GET /lens/error', 500, 'failed'],
    '/lens/view'       => ['GET /lens/view', 500, 'failed'],
    '/lens/validation' => ['GET /lens/validation', 422, 'ok'],
    '/lens/missing'    => ['GET (no route)', 404, 'ok'],
    '/lens/sql'        => ['GET /lens/sql', 500, 'failed'],
    '/lens/user'       => ['GET /lens/user', 200, 'ok'],
    '/lens/exit'       => ['GET /lens/exit', 200, 'ok'],
    '/lens/memory'     => ['GET /lens/memory', 500, 'failed'],
    '/lens/old-cache'  => ['GET (no route)', 404, 'ok'],
    '/lens/invite/[redacted]' => ['GET /lens/invite/{token}', 200, 'ok'],
    '/lens/boot'       => ['GET (no route)', 500, 'failed'],
] as $path => $expected) {
    $m = $get($path);
    $same($path, $expected, [$m['name'] ?? null, $m['status'] ?? null, $m['outcome'] ?? null]);
}
$same('count', 13, count($messages));

$normal = $get('/lens/normal/7');
$same('normal: the trace of the caller', '4bf92f3577b34da6a3ce929d0e0e4736', $normal['trace']);
$same('normal: input', ['token' => '[redacted]', 'page' => '2'], $normal['input']);
$same('normal: one statement, 15 times', [15], array_values(array_filter(array_column($normal['queries'], 'n'), static fn (int $n): bool => $n === 15)));
$same('normal: log', ['info: normal page'], array_values(array_filter(array_column($normal['timeline'], 'text'))));
$same('normal: no errors', false, isset($normal['errors']));

$same('error: one', ['RuntimeException'], array_column($get('/lens/error')['errors'], 'class'));
$same('error: where', ['routes/web.php', '{closure}'], [$first($get('/lens/error'))['file'], preg_replace('/.*(->|::)/', '', $first($get('/lens/error'))['function'])]);
$same('view: where', ['resources/views/lens-broken.blade.php', 2], [$first($get('/lens/view'))['file'], $first($get('/lens/view'))['line']]);
$same('sql: one', ['Illuminate\\Database\\UniqueConstraintViolationException'], array_column($get('/lens/sql')['errors'], 'class'));
$same('sql: message', 'SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: users.email (SQL: insert into "users" ("name", "email", "password") values (?, ...))', $get('/lens/sql')['errors'][0]['message']);
$same('nothing of the values', 0, preg_match('/Jane|jane@|a-secret|not-for/', file_get_contents($argv[1])));
$same('user', '2', $get('/lens/user')['user'] ?? null);
$same('memory: error', 'Symfony\\Component\\ErrorHandler\\Error\\FatalError', $get('/lens/memory')['errors'][0]['class'] ?? null);
$same('boot: error', 'a provider broke', $get('/lens/boot')['errors'][0]['message'] ?? null);
$same('command', ['lens-broken', 'failed', 'a command broke'], [$get('command')['name'] ?? null, $get('command')['outcome'] ?? null, $get('command')['errors'][0]['message'] ?? null]);

exit($failed > 0 ? 1 : 0);
