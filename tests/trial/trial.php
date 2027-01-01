<?php

// The trial checks, in the container that run.sh starts. What each must be is in the calls of result().

require __DIR__ . '/pages.php';
require __DIR__ . '/lensd.php';
set_error_handler(static fn (int $level, string $message, string $file, int $line) => error_reporting() & $level ? throw new ErrorException($message, 0, $level, $file, $line) : false);

$isQuick = ($argv[1] ?? '') === 'quick';
$pairs   = $isQuick ? 200 : 1500;
$seconds = $isQuick ? 8 : 60;
$table   = [];
$failed  = false;

/** @param ?bool $isGood null: only a number */
$result = static function (string $what, ?bool $isGood, string $numbers) use (&$table, &$failed): void {
    $failed  = $failed || $isGood === false;
    $table[] = sprintf('%-45s %-5s %s', $what, match ($isGood) { true => 'pass', false => 'FAIL', null => '-' }, $numbers);
    fwrite(STDERR, '.');
};

/** What was asked since the last time, and what became of it. */
$account = static function () use (&$last): array {
    Lensd::finish();
    $now  = ['asked_pages' => Asked::$pages, 'asked_errors' => Asked::$errors] + Lensd::counts();
    $new  = array_map(static fn (int $a, int $b): int => $a - $b, $now, $last ?? array_fill(0, count($now), 0));
    $new  = array_combine(array_keys($now), $new);
    $last = array_values($now);
    $new['is_exact'] = $new['asked_pages'] === $new['pages'] + $new['dropped_pages']
        && $new['asked_errors'] === $new['errors'] + $new['dropped_errors']
        && $new['errors'] === $new['in_issues'] && $new['twice'] === 0;
    $new['text'] = sprintf('errors: %d made = %d stored + %d dropped; pages: %d = %d + %d', $new['asked_errors'], $new['errors'],
        $new['dropped_errors'], $new['asked_pages'], $new['pages'], $new['dropped_pages'])
        . ($new['is_exact'] ? '' : sprintf(' NOT EQUAL (in issues %d, twice %d)', $new['in_issues'], $new['twice']));

    return $new;
};

// 1 to 3. On a machine of GitHub's the times say little, so they cannot fail there.
Lensd::start();
$isFast = static fn (array $added): ?bool => $isQuick ? null : $added['median'] < 1 && $added['p95'] < 1;
$normal = added('warm', false, $pairs);
$result('1 normal page, under 1 ms', $isFast($normal), $normal['text']);
$error = added('warm', true, $pairs);
$result('2 error page, under 1 ms', $isFast($error), $error['text']);
$result('3 first page of a worker', null, added('new', false, intdiv($pairs, 5))['text']);
$account();

// 4. The time is compared with check 1, where lensd runs.
$isNoLonger = static fn (array $added): bool => $added['median'] - $normal['median'] < ($isQuick ? 1 : 0.1);
Lensd::signal(19);
$stopped = added('warm', false, intdiv($pairs, 3));
$result('4 lensd stopped (SIGSTOP): pages not slower', $isNoLonger($stopped), $stopped['text']);
Lensd::signal(18);
Lensd::stop();
$absent = added('warm', false, intdiv($pairs, 3));
$result('4 lensd not running: pages not slower', $isNoLonger($absent), $absent['text']);
Lensd::start();
$all = $account();
$result('4 after both: nothing lost', $all['is_exact'] && $all['dropped_pages'] + $all['dropped_errors'] === 0, $all['text']);

// Empty lines, which lensd skips, take most of the room: filling it with pages takes minutes.
$fill = static function (int $mb): void {
    clearstatcache();
    for ($free = ($mb << 20) - filesize(LENS . '/inbox/inbox.ndjson'); $free > 0; $free -= 1 << 20) {
        file_put_contents(LENS . '/inbox/inbox.ndjson', str_repeat("\n", min($free, 1 << 20)), FILE_APPEND);
    }
};
$dropped = static fn (string $letter): int => substr_count((string) @file_get_contents(LENS . '/inbox/dropped'), $letter);
Lensd::signal(19);
page('warm-with', false);
$fill(60);
load('load-with', 10, static fn (float $since): bool => $dropped('m') < 500 && $since < 60);
$tooSoon = $dropped('e');
$fill(124);
load('load-with', 1, static fn (float $since): bool => $dropped('e') < 50 && $since < 60);
Lensd::signal(18);
$all = $account();
$result('4 inbox full: drops counted, errors last', $all['is_exact'] && $tooSoon === 0 && $all['dropped_pages'] > 0 && $all['dropped_errors'] > 0, $all['text']);

// 5 and 6
$for = static fn (float $seconds): Closure => static fn (float $since): bool => $since < $seconds;
Lensd::stop();
Lensd::start();   // its highest memory begins again
$cpu = Lensd::cpuSeconds();
load('load-with', 10, $for($seconds));
$began    = microtime(true);
$all      = $account();
$finished = microtime(true) - $began;
$cpu      = Lensd::cpuSeconds() - $cpu;
$memory   = Lensd::highestMemoryMb();
$result("5 full load, {$seconds} s: no error lost", $all['is_exact'] && $all['dropped_errors'] === 0, $all['text']);

$isKilled = $isStarted = false;
load('load-with', 10, static function (float $since) use ($seconds, &$isKilled, &$isStarted): bool {
    if (! $isKilled && $since > $seconds / 6) {
        Lensd::stop(9);
        $isKilled = true;
    }
    if (! $isStarted && $since > $seconds / 6 + 1) {
        Lensd::startSoon();
        $isStarted = true;
    }

    return $since < $seconds / 3;
});
$killed = $account();
$result('5 the same with kill -9: no error lost', $killed['is_exact'] && $killed['dropped_errors'] === 0, $killed['text']);
$result('6 lensd under that load', null, sprintf('%.0f ms of processor for 1,000 stored, %.0f MB memory at most, done %.0f s after the load',
    $cpu * 1e6 / ($all['pages'] + $all['errors']), $memory, $finished));

// 7. In turns, because the machine may be slower for a while.
$rates = [];
for ($round = 0; $round < 6; $round++) {
    foreach ($round % 2 === 0 ? ['with', 'without'] : ['without', 'with'] as $app) {
        $rates[$app][] = load("load-{$app}", 10, $for($seconds / 12));
        Lensd::finish();   // what it still had to do is not the other one's problem
    }
}
$lost = array_map(static fn (float $with, float $without): float => (1 - $with / $without) * 100, $rates['with'], $rates['without']);
$result('7 pages per second, same processors', null, sprintf('%.0f without Lens, %.0f with: %.1f%% fewer (in turns: %.1f to %.1f%%)',
    at(0.5, $rates['without']), at(0.5, $rates['with']), at(0.5, $lost), min($lost), max($lost)));

echo "\n", implode("\n", $table), "\n";
exit($failed ? 1 : 0);
