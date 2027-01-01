<?php

// What lensd stored, one JSON document on each line: stored.php lens.sqlite
$db = new PDO("sqlite:{$argv[1]}", options: [PDO::ATTR_TIMEOUT => 5]);
foreach ($db->query('SELECT kind, trace, data FROM events ORDER BY id') as $event) {
    echo json_encode(['kind' => $event['kind'], 'trace' => $event['trace']] + json_decode($event['data'], true)), "\n";
}
