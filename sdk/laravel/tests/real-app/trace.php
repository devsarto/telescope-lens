<?php

// Whether the core has the request, its error and the error in the browser under one trace: trace.php lens.sqlite <trace>

$expected = [
    'occurrence: Cannot read properties of undefined (reading \'total\')',
    'occurrence: it broke',
    'request: /lens/error',
];
$db    = new PDO('sqlite:' . $argv[1]);
$until = microtime(true) + 20;
do {
    usleep(200_000);
    $select = $db->prepare('SELECT kind, data FROM events WHERE trace = ?');
    $select->execute([$argv[2]]);
    $found = array_map(static function (array $event): string {
        $data = json_decode($event['data'], true);

        return $event['kind'] . ': ' . ($event['kind'] === 'request' ? $data['path'] : $data['errors'][0]['message']);
    }, $select->fetchAll(PDO::FETCH_ASSOC));
    sort($found);
} while (count($found) < count($expected) && microtime(true) < $until);

echo $found === $expected ? "ok    one trace: the request, its error and the error in the browser\n" : 'WRONG one trace: ' . json_encode($found) . "\n";
exit($found === $expected ? 0 : 1);
