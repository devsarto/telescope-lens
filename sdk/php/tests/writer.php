<?php

// Puts messages in an inbox: writer.php <folder> <name> <how many> <longest, in bytes> [<when to start>]. Prints the slowest one in ms.

use Lens\Inbox;

require __DIR__ . '/../../../vendor/autoload.php';

[, $folder, $name, $count, $longest] = $argv;
$inbox = new Inbox($folder);
$slowest = 0;
$lost = 0;
class_exists(Inbox::class);
while (microtime(true) < (float) ($argv[5] ?? 0));
for ($i = 0; $i < (int) $count; $i++) {
    $body  = str_repeat(chr(97 + $i % 26), $i % 100 === 0 ? (int) $longest : random_int(1, 2000));
    $line  = json_encode(['id' => "{$name}-{$i}", 'body' => $body, 'sum' => crc32($body)]);
    $start = hrtime(true);
    $lost += $inbox->put($line, false) ? 0 : 1;
    $slowest = max($slowest, (hrtime(true) - $start) / 1e6);
}
echo json_encode(['slowest' => $slowest, 'lost' => $lost]);
