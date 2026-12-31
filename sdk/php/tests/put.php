<?php

// Puts messages in an inbox without Composer: put.php <folder> <how many>. Prints how many were kept.

require __DIR__ . '/load.php';
$inbox = new Lens\Inbox($argv[1]);
for ($i = $kept = 0; $i < (int) $argv[2]; $i++) {
    $kept += (int) $inbox->put('{}', false);
}
echo $kept, "\n";
