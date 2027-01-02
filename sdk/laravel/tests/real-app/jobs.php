<?php

// Whether lensd has what jobs.sh made the application do: jobs.php lens.sqlite

$thrown  = 'RuntimeException';
$timeout = 'Illuminate\Queue\TimeoutExceededException';
$tries   = 'Illuminate\Queue\MaxAttemptsExceededException';
$memory  = 'Symfony\Component\ErrorHandler\Error\FatalError';

// Under the trace of each request: the outcome of each attempt of its job, and the error in it.
$expected = [
    'done'     => [['ok', null]],
    'flaky'    => [['failed', $thrown], ['ok', null]],
    'fails'    => [['failed', $thrown], ['failed', $thrown]],
    'gives-up' => [['failed', 'Illuminate\Queue\ManuallyFailedException']],
    'sync'     => [['ok', null]],
    'after'    => [['ok', null]],
    'slow'     => [['failed', $timeout], ['failed', $timeout]],
    'memory'   => [['failed', $memory], ['failed', $memory], ['failed', $tries]],
    'killed'   => [['failed', $tries]],   // nothing can be written by a process that gets SIGKILL
    'exit'     => [['failed', null], ['failed', null], ['failed', $tries]],
];
$tasks = ['a closure' => 'ok', 'lens-broken' => 'failed', 'lens-exits' => 'failed', 'lens-good' => 'ok', 'lens-good --slow' => 'ok',
    'lens-killed' => 'failed', 'lens-returns' => 'failed', 'never' => 'skipped'];
// Each failure once, whatever this Laravel says about it itself.
$issues = ['a command broke' => 1, 'an ignored command broke' => 1, 'Scheduled task [lens-exits] failed with exit code 1.' => 1,
    'Scheduled task [lens-killed] failed with exit code 137.' => 1, 'Scheduled task [lens-returns] failed with exit code 1.' => 1];

$db    = new PDO('sqlite:' . $argv[1]);
$read  = static function () use ($db): array {
    $all = [];
    foreach ($db->query("SELECT trace, data FROM events WHERE kind IN ('request', 'job', 'command', 'cron') ORDER BY time, id") as $row) {
        $all[$row['trace']][] = json_decode($row['data'], true);
    }

    return $all;
};
$of = static fn (array $messages, string $kind): array => array_values(array_filter($messages, static fn (array $m): bool => $m['kind'] === $kind));
// What each message says of itself.
$facts = static function (array $traces) use ($of): array {
    $found = [];
    foreach ($traces as $messages) {
        $path = $of($messages, 'request')[0]['path'] ?? '';
        foreach ([...$of($messages, 'job'), ...$of($messages, 'command'), ...$of($messages, 'cron')] as $m) {
            if (isset($m['facts']['wait_ms'])) {
                $m['facts']['wait_ms'] = $m['facts']['wait_ms'] < 60_000 ? 'short' : 'long';
            }
            $found[] = ($m['kind'] === 'job' ? basename($path) : $m['name']) . ' ' . json_encode($m['facts'] ?? null);
        }
    }

    return $found;
};
$expectedFacts = [
    'done {"queue":"default","connection":"database","attempt":1,"max_tries":2,"wait_ms":"short"}',
    'flaky {"queue":"default","connection":"database","attempt":1,"max_tries":2,"wait_ms":"short","released":true}',
    'flaky {"queue":"default","connection":"database","attempt":2,"max_tries":2}',
    'sync {"queue":"sync","connection":"sync","attempt":1,"max_tries":2}',
    'lens-good {"exit_code":0}',
    'lens-returns {"exit_code":1}',
    'lens-exits null',   // it ended before its code was known
    'lens-good {"expression":"* * * * *","time_zone":"UTC"}',
    'never {"expression":"* * * * *","time_zone":"UTC"}',
];
$tell = static function (array $traces) use ($of): array {
    $jobs = $crons = $commands = [];
    foreach ($traces as $messages) {
        $path = $of($messages, 'request')[0]['path'] ?? '';
        if (str_starts_with($path, '/lens/job/')) {
            $jobs[substr($path, 10)] = array_map(static fn (array $m): array => [$m['outcome'], $m['errors'][0]['class'] ?? null], $of($messages, 'job'));
        }
        foreach ($of($messages, 'cron') as $cron) {
            $crons[$cron['name']]    = $cron['outcome'];
            $commands[$cron['name']] = array_map(static fn (array $m): string => "{$m['kind']} {$m['name']} {$m['outcome']}", [...$of($messages, 'command'), ...$of($messages, 'job')]);
        }
    }
    ksort($crons);
    ksort($commands);

    return [$jobs, $crons, $commands];
};
$inside = ['a closure' => ['job App\LensTask ok'], 'lens-broken' => ['command lens-broken failed'],
    'lens-exits' => ['command lens-exits ok'],   // PHP does not say with what it called exit()
    'lens-good' => ['command lens-good ok'], 'lens-good --slow' => ['command lens-good ok'],
    'lens-killed' => [], 'lens-returns' => ['command lens-returns failed'], 'never' => []];
$counted = static fn (): array => $db->query("SELECT message, count FROM issues WHERE message LIKE '%command%' OR message LIKE 'Scheduled%' OR message LIKE '%signal%' ORDER BY lower(message)")->fetchAll(PDO::FETCH_KEY_PAIR);

$until = microtime(true) + 20;
do {
    usleep(200_000);
    [$jobs, $crons, $commands] = $tell($read());
} while (([$jobs, $crons, $commands, $counted()] != [$expected, $tasks, $inside, $issues]) && microtime(true) < $until);

$failed = 0;
$same   = static function (string $what, mixed $expected, mixed $actual) use (&$failed): void {
    $failed += $expected == $actual ? 0 : 1;
    echo $expected == $actual ? "ok    {$what}\n" : "WRONG {$what}: " . json_encode($actual) . ', not ' . json_encode($expected) . "\n";
};
foreach ($expected as $what => $attempts) {
    $same("job {$what}: each attempt, under the trace of its request", $attempts, $jobs[$what] ?? null);
}
$same('scheduled tasks', $tasks, $crons);
$same('what they ran, under their traces', $inside, $commands);
$same('one issue for each failure', $issues, $counted());
$same('facts', [], array_values(array_diff($expectedFacts, $facts($read()))));
exit($failed > 0 ? 1 : 0);
