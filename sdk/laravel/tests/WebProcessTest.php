<?php

namespace Lens\Laravel\Tests;

/** What depends on the kind of process, in a process of its own: see web-process.php. */
final class WebProcessTest extends TestCase
{
    public function test_one_request_with_what_came_before_and_after_it(): void
    {
        foreach (['return', 'exit'] as $end) {
            $output = $this->runRequests(1, $end);
            self::assertSame($end === 'return' ? ['not yet'] : [], $output, 'It is written by the shutdown function.');
            $m = $this->message();
            self::assertSame('GET /page/{end}', $m['name']);
            self::assertSame(['select ? as setting', 'select ? as page'], array_column($m['queries'], 'sql'));
        }
    }

    public function test_under_octane_every_request_is_written_when_it_ends(): void
    {
        self::assertSame(['written', 'written'], $this->runRequests(2, 'return', 'LARAVEL_OCTANE=1 '));
        foreach ($this->messages() as $m) {
            self::assertSame(['select ? as page'], array_column($m['queries'], 'sql'), 'What the worker did before is not of this request.');
        }
    }

    /** @return list<string> what it printed */
    private function runRequests(int $requests, string $end, string $env = ''): array
    {
        exec($env . implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, __DIR__ . '/web-process.php', $this->inbox, (string) $requests, $end])) . ' 2>&1', $output);

        return $output;
    }
}
