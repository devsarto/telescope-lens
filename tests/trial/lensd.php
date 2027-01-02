<?php

// lensd as it runs on a server: started by artisan, beside the application, on the same processors.

const LENS = '/apps/with/storage/lens';

final class Lensd
{
    private static function command(): string
    {
        return 'cd /apps/with && exec taskset -c ' . getenv('APP_CPUS') . ' php artisan lens:start --background';
    }

    public static function start(): void
    {
        exec(self::command() . ' > /tmp/start.log 2>&1', $output, $code);
        if ($code !== 0) {
            throw new RuntimeException("lensd did not start:\n" . file_get_contents('/tmp/start.log'));
        }
    }

    /** Does not wait for it. */
    public static function startSoon(): void
    {
        exec('(' . self::command() . ') > /tmp/start.log 2>&1 &');
    }

    public static function process(): int
    {
        foreach (glob('/proc/[0-9]*/exe') as $exe) {
            if (@readlink($exe) === LENS . '/lensd') {
                return (int) basename(dirname($exe));
            }
        }
        throw new RuntimeException("lensd does not run:\n" . shell_exec('tail -n 20 ' . LENS . '/lensd.log'));
    }

    public static function signal(int $signal): void
    {
        posix_kill(self::process(), $signal);
    }

    public static function stop(int $signal = 15): void
    {
        $process = self::process();
        posix_kill($process, $signal);
        while (@readlink("/proc/{$process}/exe") !== false) {
            usleep(20_000);
        }
    }

    public static function cpuSeconds(): float
    {
        // After the name, which is in brackets: user time is the 12th, system time the 13th, in hundredths of a second.
        $fields = explode(' ', preg_replace('/.*\) /s', '', file_get_contents('/proc/' . self::process() . '/stat')));

        return ($fields[11] + $fields[12]) / 100;
    }

    public static function highestMemoryMb(): float
    {
        preg_match('/VmHWM:\s+(\d+)/', file_get_contents('/proc/' . self::process() . '/status'), $found);

        return $found[1] / 1024;
    }

    /** Waits until nothing is left in the inbox. */
    public static function finish(): void
    {
        $files = static function (): array {
            clearstatcache();

            return array_filter(glob(LENS . '/inbox/*'), static fn (string $file): bool => @filesize($file) > 0);
        };
        usleep(500_000);   // the last messages are written after the answer
        for ($end = microtime(true) + 120; $files() !== [];) {
            if (microtime(true) > $end) {
                throw new RuntimeException('lensd did not read everything in two minutes');
            }
            usleep(100_000);
        }
    }

    /** @return array<string, int> what it has counted since its database was made */
    public static function counts(): array
    {
        $db = new PDO('sqlite:' . LENS . '/lens.sqlite', options: [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);

        // Not the rows of the messages: of those it deletes the oldest when there are too many.
        return array_map('intval', $db->query("SELECT
            (SELECT sum(count - failed) FROM metrics WHERE kind = 'request') AS pages,
            (SELECT sum(failed) FROM metrics WHERE kind = 'request') AS errors,
            (SELECT sum(count) FROM issues WHERE source <> 'performance') AS in_issues,
            (SELECT sum(count) FROM issues WHERE class = 'perf.n_plus_one') AS repeating,
            (SELECT value FROM state WHERE key = 'count.dropped') AS dropped_pages,
            (SELECT value FROM state WHERE key = 'count.dropped_errors') AS dropped_errors,
            (SELECT count(*) - count(DISTINCT message_id) FROM events WHERE kind = 'request') AS twice
        ")->fetch(PDO::FETCH_ASSOC));
    }
}
