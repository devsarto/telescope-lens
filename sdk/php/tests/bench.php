<?php

// What Lens adds to a page: php -d opcache.enable_cli=1 sdk/php/tests/bench.php. Takes about 15 seconds.
// With --check it is short, and fails when an error page takes 1 ms or more.

use Lens\Inbox;
use Lens\Message;

require __DIR__ . '/../../../vendor/autoload.php';

$app     = ['release' => '1.4.0', 'environment' => 'production', 'sdk' => ['name' => 'lens-php', 'version' => '2.0.0']];
$queries = $steps = $frames = [];
for ($i = 0; $i < 15; $i++) {
    $queries[] = ['sql' => "select `orders`.*, `users`.`name` as `customer` from `orders` inner join `users` on `users`.`id` = `orders`.`user_id` where `orders`.`column_{$i}` = ? and `orders`.`deleted_at` is null order by `created_at` desc limit 25", 'n' => $i + 1, 'ms' => 0.42 * $i];
}
for ($i = 0; $i < 30; $i++) {
    $steps[]  = $i % 3 === 0 ? ['type' => 'log', 'at' => $i * 1.5, 'text' => "warning: stock of product {$i} is low, mail sent to user{$i}@example.com"] : ['type' => 'query', 'at' => $i * 1.5, 'ms' => 0.42, 'ref' => $i % 15];
    $frames[] = ['file' => "vendor/laravel/framework/src/Illuminate/Pipeline/File{$i}.php", 'line' => 100 + $i, 'function' => "Illuminate\\Pipeline\\Pipeline->step{$i}", 'in_app' => $i % 5 === 0];
}
$input   = ['email' => 'jane@example.com', 'password' => 'hunter2', 'coupon' => 'SPRING', 'address' => ['street' => 'Main Street 1', 'city' => 'Berlin'], 'note' => str_repeat('Please ring twice. ', 10)];
$request = ['kind' => 'request', 'app' => $app, 'name' => 'POST /orders/{id}', 'path' => '/orders/7', 'ms' => 84.2, 'user' => 42, 'input' => $input];
$pages   = [
    'normal' => $request + ['status' => 200, 'queries' => array_slice($queries, 0, 5), 'timeline' => array_slice($steps, 0, 8)],
    'error'  => $request + ['status' => 500, 'queries' => $queries, 'timeline' => $steps,
        'errors' => [['class' => 'Illuminate\\Database\\QueryException', 'message' => 'SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry for jane@example.com ' . str_repeat('(SQL: insert into `orders`) ', 10), 'frames' => $frames]]],
    // Every list and text as long as the format allows.
    'worst' => $request + ['status' => 500, 'queries' => array_fill(0, 200, ['sql' => str_repeat('select `id` from `orders` where `id` = ? ', 50), 'n' => 1]),
        'timeline' => array_fill(0, 500, ['type' => 'log', 'text' => str_repeat('mail sent to jane@example.com, password=abc ', 25)]),
        'errors'   => array_fill(0, 10, ['class' => 'E', 'message' => str_repeat('no user jane@example.com ', 80), 'frames' => array_fill(0, 100, ['file' => str_repeat('é', 500), 'line' => 1])])],
];

$isCheck = ($argv[1] ?? '') === '--check';
if (isset($argv[1]) && ! $isCheck) {   // the first message of a new process
    $start = hrtime(true);
    (new Inbox($argv[2]))->put(Message::line($pages[$argv[1]]), false);
    echo (hrtime(true) - $start) / 1e6;
    exit;
}

/** @param list<float> $times */
function report(string $name, array $times): float
{
    sort($times);
    printf("%-36s median %.3f ms   p95 %.3f ms\n", $name, $times[intdiv(count($times), 2)], $times[(int) (count($times) * 0.95)]);

    return $times[intdiv(count($times), 2)];
}

$folder = sys_get_temp_dir() . '/lens-bench-' . getmypid();
$inbox  = new Inbox($folder);
$opcache = function_exists('opcache_get_status') && (opcache_get_status(false)['opcache_enabled'] ?? false);
echo 'PHP ' . PHP_VERSION . ', opcache ' . ($opcache ? 'on' : 'OFF') . "\n";
if ($isCheck) {
    unset($pages['worst']);
}
foreach ($pages as $name => $page) {
    $build = $write = $both = $first = [];
    for ($i = 0; $i < ($isCheck ? 1000 : ($name === 'worst' ? 200 : 20_000)); $i++) {
        $start = hrtime(true);
        $line  = Message::line($page);
        $built = hrtime(true);
        $inbox->put($line, false);
        $done  = hrtime(true);
        [$build[], $write[], $both[]] = [($built - $start) / 1e6, ($done - $built) / 1e6, ($done - $start) / 1e6];
        if ($i % 100 === 0) {
            unlink($folder . '/' . Inbox::FILE);
        }
    }
    for ($i = 0; $i < ($isCheck ? 5 : 100); $i++) {
        $first[] = (float) shell_exec(implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, '-d', 'opcache.enable_cli=1', __FILE__, $name, $folder])));
    }
    echo "\n{$name} page, " . strlen($line) . " bytes\n";
    report('  build and mask', $build);
    report('  write', $write);
    $median = report('  both', $both);
    $isSlow = ($isSlow ?? false) || ($name === 'error' && $median >= 1);
    report('  new process, code not loaded yet', $first);
}
array_map(unlink(...), glob($folder . '/*'));
rmdir($folder);
if ($isCheck && $isSlow) {
    echo "\nToo slow: an error page must take less than 1 ms.\n";
    exit(1);
}
