<?php

// Root puts messages in a folder of another user while signals and a time limit come in: interrupted.php <folder>.
// Without a second argument it starts each case as a process of its own and checks what that said.

require __DIR__ . '/load.php';

[, $folder] = $argv;
$case  = $argv[2] ?? null;
$inbox = new Lens\Inbox($folder);
$who   = static fn (): string => posix_geteuid() . ':' . posix_getegid() . ' ' . decoct(umask());

if ($case === null) {
    $failed = false;
    foreach (['signals' => 1, 'throw' => 1, 'exit' => 60, 'limit' => 5] as $case => $times) {
        $wrong = [];
        for ($i = 0; $i < $times; $i++) {
            $out = shell_exec(PHP_BINARY . ' -d display_errors=0 ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($folder) . " {$case} 2>/dev/null");
            if (! str_ends_with(trim((string) $out), 'fine')) {
                $wrong[] = trim((string) $out);
            }
        }
        $failed = $failed || $wrong !== [];
        echo $wrong === [] ? 'ok: ' : 'WRONG: ', "{$case}, {$times} times ", $wrong === [] ? trim((string) $out) : implode(' | ', array_slice($wrong, 0, 3)), "\n";
    }
    exit($failed ? 1 : 0);
}

umask(0022);
$inbox->put('{}', false);
if ($case === 'limit') {
    // It counts the time of the processor, so it comes inside put() almost always.
    register_shutdown_function(static function () use ($who, $inbox): void {
        $kept = $inbox->put('{}', false);
        echo $who() === '0:0 22' && $kept ? 'fine' : $who();
    });
    set_time_limit(1);
    while (true) {
        $inbox->put('{}', false);
    }
}

$handled  = $wrong = $thrown = $caught = 0;
$isEnding = $canThrow = false;
pcntl_async_signals(true);
pcntl_signal(SIGUSR1, static function () use (&$handled, &$wrong, &$isEnding, &$thrown, &$canThrow, $who, $case): void {
    if ($isEnding) {
        return;
    }
    $handled++;
    $wrong += $who() === '0:0 22' ? 0 : 1;
    if ($case === 'exit' && $handled > 20) {
        $isEnding = true;
        exit;
    }
    if ($canThrow) {
        $canThrow = false;   // not again in the "catch" of this script
        $thrown++;
        throw new DomainException('of the application');
    }
});
if ($case === 'exit') {
    register_shutdown_function(static function () use (&$wrong, $who): void {
        echo $who() === '0:0 22' && $wrong === 0 ? 'fine' : $who();
        posix_kill(getmypid(), SIGKILL);   // the other process sees that this one is gone
    });
}
$parent = getmypid();
if (pcntl_fork() === 0) {
    while (posix_getppid() === $parent && posix_kill($parent, SIGUSR1)) {
        usleep(random_int(1, 300));
    }
    posix_kill(getmypid(), SIGKILL);
}
$lost = 0;
for ($end = microtime(true) + 5; microtime(true) < $end;) {
    try {
        $canThrow = $case === 'throw';
        $lost    += $inbox->put('{}', false) ? 0 : 1;
        $canThrow = false;
    } catch (DomainException) {
        $caught++;
    }
}
$isEnding = true;
$isFine = $wrong === 0 && $lost === 0 && $handled > 1000 && pcntl_async_signals() && $who() === '0:0 22' && $caught === $thrown && ($case !== 'throw' || $thrown > 1000);
echo "handled {$handled}, wrong {$wrong}, lost {$lost}, caught {$caught} of {$thrown}: ", $isFine ? 'fine' : 'bad';
