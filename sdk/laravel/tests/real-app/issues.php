<?php

// Without an argument: which errors run.sh has to ask for. With the core's database: whether they became the right issues.

// Each has two occurrences, and a part of its text that no other has.
$issues = [
    'wrapped'         => ['order 1234 failed'],
    'two'             => ['no mail', 'no printer'],   // two issues from one request
    'no-table'        => ['no such table: shops'],
    'no-other-table'  => ['no such table: trucks'],
    'list'            => ['no such table: vans'],
    'no-column'       => ['no column named colour'],
    'no-other-column' => ['no column named size'],
    'twice'           => ['UNIQUE constraint failed'],
    'user'            => ['[App\\Models\\User]'],
    'other-model'     => ['[App\\Models\\User@anonymous]'],
    'variable'        => ['$missing'],
    'other-variable'  => ['$absent'],
    'property'        => ['stdClass::$colour'],
    'other-property'  => ['stdClass::$size'],
    'method'          => ['User::colour()'],
    'other-method'    => ['User::size()'],
    'view'            => ['[shop.colour]'],
    'other-view'      => ['[shop.size]'],
    'route'           => ['Route [colour]'],
    'other-route'     => ['Route [size]'],
];
if (! isset($argv[1])) {
    exit(implode("\n", array_keys($issues)) . "\n");
}

$issues   = array_merge(...array_values($issues));
$expected = 2 * count($issues);
$until    = microtime(true) + 20;
do {
    usleep(200_000);
    try {
        $db     = new PDO('sqlite:' . $argv[1]);
        $stored = $db->query('SELECT id, class, message, count FROM issues ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException) {
        $stored = [];   // the core is still making it
    }
} while (array_sum(array_column($stored, 'count')) < $expected && microtime(true) < $until);

$failed = count($stored) === count($issues) ? 0 : 1;
echo count($stored), ' issues, ', count($issues), " expected\n";
foreach ($issues as $text) {
    $found = array_values(array_filter($stored, static fn (array $issue): bool => str_contains($issue['message'], $text)));
    $isOne = count($found) === 1 && (int) $found[0]['count'] === 2;
    $failed += $isOne ? 0 : 1;
    echo $isOne ? 'ok    ' : 'WRONG ', $text, $isOne ? '' : ': ' . json_encode($found), "\n";
}

// The issue has the error that was thrown, and the ones that led to it are with it.
$id     = array_values(array_filter($stored, static fn (array $issue): bool => str_ends_with($issue['message'], 'failed') && $issue['class'] === 'RuntimeException'))[0]['id'] ?? 0;
$chains = array_map(
    static fn (string $data): array => array_column(json_decode($data, true)['errors'], 'message'),
    $db->query('SELECT data FROM events WHERE issue_id = ' . (int) $id . ' ORDER BY id')->fetchAll(PDO::FETCH_COLUMN),
);
$isRight = $chains === [['order 77 failed', 'no stock', 'truck is late'], ['order 1234 failed', 'no stock', 'truck is late']];
echo $isRight ? "ok    the chain\n" : 'WRONG the chain: ' . json_encode($chains) . "\n";
exit($failed === 0 && $isRight ? 0 : 1);
