<?php

namespace Lens\Laravel\Tests;

use Composer\Autoload\ClassLoader;
use PHPUnit\Framework\Attributes\DataProvider;

/** What artisan commands leave behind when they are programs of their own, which can be killed and make children: see artisan.php. */
final class ProgramTest extends TestCase
{
    /** One failure is one error, whoever can tell it: the command, or the scheduler when the command could not. */
    public static function failures(): array
    {
        $byScheduler = 'Scheduled task [%s] failed with exit code ';
        $failures    = [
            'throws'              => ['disk is full'],
            'returns'             => [$byScheduler . '1.'],
            'exits'               => [$byScheduler . '1.'],
            'reports-and-returns' => ['no paper'],
            'memory'              => ['Allowed memory size of'],
            'ignored:throws'      => ['disk is full'],
            'ignored:returns'     => [$byScheduler . '1.'],
            'ignored:exits'       => [$byScheduler . '1.'],
            // Symfony can say it too, when no shell is between the two.
            'killed'                => ['/signal(ed)? .*9|exit code 137/'],
            'ignored:killed'        => ['/signal(ed)? .*9|exit code 137/'],
            'reports-and-is-killed' => ['no paper', '/signal(ed)? .*9|exit code 137/'],
            'reports'               => ['no paper'],
        ];
        $all = [];
        foreach ($failures as $command => $errors) {
            $all[$command]                     = [$command, $errors, false];
            $all[$command . ' in background'] = [$command, $errors, true];
        }

        return $all;
    }

    /** @param list<string> $expected parts of the messages of its errors, or patterns */
    #[DataProvider('failures')]
    public function test_a_scheduled_command_that_fails_is_one_error(string $command, array $expected, bool $inBackground): void
    {
        $this->program('schedule:run', ['SCHEDULE' => $command, 'IN_BACKGROUND' => (int) $inBackground]);
        $isIgnored = str_starts_with($command, 'ignored:');
        $messages  = $this->messagesWith($isIgnored ? null : 'cron');
        $errors    = array_merge(...array_map(static fn (array $m): array => array_column($m['errors'] ?? [], 'message'), $messages));
        self::assertCount(count($expected), $errors, json_encode($errors));
        foreach ($expected as $i => $text) {
            $text[0] === '/' ? self::assertMatchesRegularExpression($text, $errors[$i]) : self::assertStringContainsString(sprintf($text, $command), $errors[$i]);
        }
        for ($i = 0; $i < 600 && ($left = glob(sys_get_temp_dir() . '/lens-told-*')) !== []; $i++) {
            usleep(100_000);   // the background again
        }
        self::assertSame([], $left);
        $outcomes = array_column(array_filter($messages, static fn (array $m): bool => $m['kind'] === 'cron'), 'outcome');
        self::assertSame($isIgnored ? [] : [$command === 'reports' ? 'ok' : 'failed'], $outcomes);
        if (! $isIgnored) {
            self::assertCount(1, array_unique(array_column($messages, 'trace')));
        }
    }

    public function test_errors_of_a_command_that_is_killed_are_not_lost(): void
    {
        $this->program('reports-and-is-killed');
        $m = $this->message();
        self::assertSame(['error', 'no paper'], [$m['kind'], $m['errors'][0]['message']]);
        self::assertArrayHasKey('trace', $m);
    }

    public function test_a_fatal_error_ends_the_command_and_is_in_its_message(): void
    {
        $this->program('memory');
        $m = $this->message();
        self::assertSame(['command', 'failed'], [$m['kind'], $m['outcome']]);
        self::assertStringContainsString('Allowed memory size', $m['errors'][0]['message']);
    }

    /** Each child has a copy of what runs in the parent, and ends it too. */
    public function test_children_do_not_write_what_the_parent_does(): void
    {
        foreach (['forks' => ['command'], 'job-forks' => ['job', 'command']] as $command => $expected) {
            $this->program($command);
            $messages = $this->messages();
            $errors   = array_filter($messages, static fn (array $m): bool => $m['kind'] === 'error');
            self::assertCount(3, $errors, 'Of the children their own errors.');
            self::assertSame($expected, array_column(array_diff_key($messages, $errors), 'kind'));
            self::assertSame(['ok'], array_values(array_unique(array_column($messages, 'outcome'))));
            self::assertCount(1, array_unique(array_column($messages, 'trace')));
        }
    }

    /** @param array<string, string|int> $env */
    private function program(string $command, array $env = []): void
    {
        $env += ['LENS_INBOX' => $this->inbox, 'LENS_AUTOLOAD' => dirname((new \ReflectionClass(ClassLoader::class))->getFileName(), 2) . '/autoload.php'];
        $process = proc_open([PHP_BINARY, __DIR__ . '/artisan.php', $command], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $env + getenv());
        proc_close($process);
    }

    /** What is in the background can take a moment: until the message of this kind is there. */
    private function messagesWith(?string $kind): array
    {
        $messages = [];
        for ($i = 0; $i < 600; $i++) {   // a minute: on a busy machine each of the programs needs seconds to begin
            array_push($messages, ...$this->messages());
            if ($messages !== [] && ($kind === null || in_array($kind, array_column($messages, 'kind'), true))) {
                break;
            }
            usleep(100_000);
        }

        return $messages;
    }
}
