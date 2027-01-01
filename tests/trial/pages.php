<?php

// Asks for pages: in pairs, to see what the package adds, and as many as the application can serve.

const PARALLEL = 8;   // as many as the pools in fpm.conf have workers

/** What was asked of the application with the package. lensd must know of each. */
final class Asked
{
    public static int $pages  = 0;
    public static int $errors = 0;
}

/** @param string $pool one of fpm.conf */
function prepare(CurlHandle $curl, string $pool, bool $isError): void
{
    curl_setopt_array($curl, [
        CURLOPT_URL            => "http://{$pool}" . ($isError ? '/lens/error' : '/lens/normal/7'),
        CURLOPT_CONNECT_TO     => ['::127.0.0.1:80'],
        CURLOPT_PRIVATE        => $isError ? 'error' : 'page',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
    ]);
    if (str_ends_with($pool, '-with')) {
        $isError ? Asked::$errors++ : Asked::$pages++;
    }
}

function checkAnswer(CurlHandle $curl): void
{
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if ($status !== (curl_getinfo($curl, CURLINFO_PRIVATE) === 'error' ? 500 : 200)) {
        throw new RuntimeException(curl_getinfo($curl, CURLINFO_EFFECTIVE_URL) . " answered {$status} " . curl_error($curl));
    }
}

/** @return array{float, float} milliseconds until the answer, and until the worker was done: Lens writes after the answer */
function page(string $pool, bool $isError): array
{
    static $curls = [];
    $curl = $curls[$pool] ??= curl_init();
    prepare($curl, $pool, $isError);
    @unlink('/dev/shm/time');
    $start = hrtime(true);
    curl_exec($curl);
    $answered = (hrtime(true) - $start) / 1e6;
    checkAnswer($curl);
    while (! str_ends_with($all = (string) @file_get_contents('/dev/shm/time'), "\n")) {
        usleep(100);
    }

    return [$answered, (float) $all];
}

/**
 * What the package adds, in milliseconds. The median is of the differences of the pairs. The p95 is the one of all pages
 * with the package minus the one of all pages without: how much slower the slow pages are.
 *
 * @return array{median: float, p95: float, text: string} the numbers are for the whole time of the worker
 */
function added(string $kind, bool $isError, int $pairs): array
{
    $times = [];
    for ($i = -20; $i < $pairs; $i++) {   // the first ones only warm up
        // One right after the other, and the first one also changes: what slows the machine down slows down both.
        foreach ($i % 2 === 0 ? ['with', 'without'] : ['without', 'with'] as $app) {
            $time = page("{$kind}-{$app}", $isError);
            if ($kind === 'new') {
                usleep(15_000);   // the next worker starts
            }
            if ($i >= 0) {
                $times[$app][] = $time;
            }
        }
    }
    foreach (['answer', 'all'] as $column => $name) {
        [$with, $without] = [array_column($times['with'], $column), array_column($times['without'], $column)];
        $$name = [
            at(0.5, array_map(static fn (float $a, float $b): float => $a - $b, $with, $without)),
            at(0.95, $with) - at(0.95, $without),
        ];
    }

    return ['median' => $all[0], 'p95' => $all[1], 'text' => sprintf(
        '%+.2f ms (p95 %+.2f) on %.1f ms; before the answer %+.2f (p95 %+.2f)', ...[...$all, at(0.5, $without), ...$answer],
    )];
}

function at(float $part, array $numbers): float
{
    sort($numbers);

    return $numbers[(int) (count($numbers) * $part)];
}

/**
 * Keeps all workers of a pool busy. One page in $errorEvery is an error.
 *
 * @param Closure(float): bool $goOn is asked after each page, with the seconds since the start
 * @return float pages per second
 */
function load(string $pool, int $errorEvery, Closure $goOn): float
{
    $multi = curl_multi_init();
    $sent  = 0;
    $send  = static function (CurlHandle $curl) use ($multi, $pool, $errorEvery, &$sent): void {
        prepare($curl, $pool, ++$sent % $errorEvery === 0);
        curl_multi_add_handle($multi, $curl);
    };
    $start = microtime(true);
    for ($i = 0; $i < PARALLEL; $i++) {
        $send(curl_init());
    }
    for ($open = PARALLEL; $open > 0;) {
        curl_multi_exec($multi, $running);
        while ($done = curl_multi_info_read($multi)) {
            checkAnswer($done['handle']);
            curl_multi_remove_handle($multi, $done['handle']);
            $goOn(microtime(true) - $start) ? $send($done['handle']) : $open--;
        }
        curl_multi_select($multi, 0.1);
    }

    return $sent / (microtime(true) - $start);
}
