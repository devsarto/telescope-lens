<?php

// Runs in the container: the same pages with and without the package, one after the other.

$get = static function (int $port, string $path): array {
    static $curls = [];
    $curl = $curls[$port] ??= curl_init();
    @unlink('/dev/shm/time');
    curl_setopt_array($curl, [CURLOPT_URL => "http://127.0.0.1:{$port}{$path}", CURLOPT_RETURNTRANSFER => true]);
    $start = hrtime(true);
    curl_exec($curl);
    $answered = (hrtime(true) - $start) / 1e6;
    if (($status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE)) !== ($path === '/lens/error' ? 500 : 200)) {
        echo "{$path} on {$port}: status {$status}\n";
        exit(1);
    }
    while (($all = (string) @file_get_contents('/dev/shm/time')) === '' || ! str_ends_with($all, "\n")) {
        usleep(100);
    }

    return [$answered, (float) $all];
};
$at = static function (array $times, float $part): float {
    sort($times);

    return $times[(int) (count($times) * $part)];
};

// Each page is asked for with and without the package, one right after the other: a pair. The two p95 are of all pages with
// and all pages without, so their difference says how much slower the slow pages are, and can be less than the median.
printf("%-48s %15s   %15s   %s\n", 'milliseconds', 'without: median / p95', 'with: median / p95', 'added: median of the pairs | p95 with minus p95 without');
foreach ([['normal page', '/lens/normal/7', 8001, 1500], ['error page', '/lens/error', 8001, 1500],
    ['normal page, new worker', '/lens/normal/7', 8003, 300], ['error page, new worker', '/lens/error', 8003, 300]] as [$name, $path, $port, $times]) {
    $with = $without = [];
    for ($i = -20; $i < $times; $i++) {
        // In turns, and the first one also changes: what slows the machine down slows down both.
        foreach ($i % 2 === 0 ? [0, 1] : [1, 0] as $isWithout) {
            $time = $get($port + $isWithout, $path);
            if ($port === 8003) {
                usleep(15_000);   // the next worker starts
            }
            if ($i >= 0) {
                $isWithout ? $without[] = $time : $with[] = $time;
            }
        }
    }
    foreach (['until the response', 'all, after it included'] as $place => $what) {
        [$a, $b] = [array_column($without, $place), array_column($with, $place)];
        $added    = array_map(static fn (float $with, float $without): float => $with - $without, $b, $a);
        $isSlow   = ($isSlow ?? false) || ($port === 8001 && $at($added, 0.5) >= 1);
        printf("%-24s%-24s %6.2f / %6.2f   %6.2f / %6.2f   %+.2f | %+.2f\n", $name, $what, $at($a, 0.5), $at($a, 0.95), $at($b, 0.5), $at($b, 0.95), $at($added, 0.5), $at($b, 0.95) - $at($a, 0.95));
    }
}
if ($isSlow) {
    echo "Too slow: a page must take less than 1 ms longer.\n";
    exit(1);
}
