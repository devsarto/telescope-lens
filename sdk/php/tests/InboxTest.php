<?php

namespace Lens\Tests;

use Lens\Inbox;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/flock.php';

final class InboxTest extends TestCase
{
    public static \Closure $beforeLock;

    private string $folder;

    protected function setUp(): void
    {
        self::$beforeLock = static fn () => null;
        $this->folder = sys_get_temp_dir() . '/lens-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->folder)) {
            chmod($this->folder, 0700);
            array_map(unlink(...), glob($this->folder . '/*'));
            rmdir($this->folder);
        }
    }

    public function test_a_message_is_one_line(): void
    {
        $inbox = new Inbox($this->folder);
        self::assertTrue($inbox->put('{"a":1}', false));
        self::assertTrue($inbox->put('{"a":2}', true));
        self::assertSame(['{"a":1}', '{"a":2}'], $this->lines());
        self::assertFileDoesNotExist($this->folder . '/' . Inbox::DROPPED);
    }

    public function test_only_the_owner_can_read_it(): void
    {
        $mask = umask(0);
        try {
            (new Inbox($this->folder))->put('{}', false);
            (new Inbox($this->folder, 0))->put('{}', false);
        } finally {
            umask($mask);
        }
        self::assertSame(0700, fileperms($this->folder) & 0777);
        self::assertSame(0600, fileperms($this->folder . '/' . Inbox::FILE) & 0777);
        self::assertSame(0600, fileperms($this->folder . '/' . Inbox::DROPPED) & 0777);
    }

    /** @return iterable<array{int, int, int}> the mode of the folder it is made in, of the inbox and of its files */
    public static function parents(): iterable
    {
        yield 'its group can write'     => [0775, 0770, 0660];
        yield 'its group can only read' => [0755, 0700, 0600];
        yield 'others can, not its group' => [0757, 0700, 0600];
    }

    #[DataProvider('parents')]
    public function test_the_group_can_use_it_when_it_can_write_to_the_folder_above(int $parent, int $folder, int $file): void
    {
        $above = $this->folder;
        mkdir($above);
        chmod($above, $parent);
        $this->folder = $above . '/inbox';
        try {
            self::assertTrue((new Inbox($this->folder))->put('{}', false));
            self::assertSame([$folder, $file], [fileperms($this->folder) & 0777, fileperms($this->folder . '/' . Inbox::FILE) & 0777]);
        } finally {
            $this->tearDown();
            rmdir($above);
        }
    }

    public function test_it_writes_through_no_link(): void
    {
        $other = $this->folder . '/other';
        (new Inbox($this->folder))->put(null, false);
        file_put_contents($other, 'mine');
        foreach (['symlink' => $other, 'link' => $other] as $make => $target) {
            $make($target, $this->folder . '/' . Inbox::FILE);
            self::assertFalse((new Inbox($this->folder))->put('{}', false));
            self::assertSame('mine', file_get_contents($other));
            unlink($this->folder . '/' . Inbox::FILE);
        }
        symlink($this->folder . '/new', $this->folder . '/' . Inbox::FILE);
        self::assertFalse((new Inbox($this->folder))->put('{}', false));
        self::assertFileDoesNotExist($this->folder . '/new');
        self::assertSame('mmmm', file_get_contents($this->folder . '/' . Inbox::DROPPED));
    }

    public function test_a_signal_waits_until_the_message_is_written(): void
    {
        $umask = $seen = umask();
        self::$beforeLock = static fn (): bool => posix_kill(getmypid(), SIGUSR1);
        $wasAsync = pcntl_async_signals(true);
        pcntl_signal(SIGUSR1, function () use (&$seen): void {
            $seen = [umask(), $this->lines()];
            throw new \DomainException('of the application');
        });
        try {
            (new Inbox($this->folder))->put('{}', false);
            self::fail('The exception is gone.');
        } catch (\DomainException) {
            self::assertSame([$umask, ['{}']], $seen);
            self::assertSame($umask, umask());
            self::assertTrue(pcntl_async_signals());
        } finally {
            pcntl_signal(SIGUSR1, SIG_DFL);
            pcntl_async_signals($wasAsync);
        }
    }

    public function test_ordinary_messages_are_dropped_first_and_counted(): void
    {
        $inbox = new Inbox($this->folder, 100);
        $line  = str_repeat('x', 38);   // 40 bytes with its newlines
        $kept  = array_map(fn (bool $isError): bool => $inbox->put($line, $isError), [false, false, false, true, true, true, true, false]);

        self::assertSame([true, true, false, true, true, true, false, false], $kept);
        self::assertSame(array_fill(0, 5, $line), $this->lines());
        self::assertSame('mem', file_get_contents($this->folder . '/' . Inbox::DROPPED));
    }

    public function test_no_message_counts_as_a_drop(): void
    {
        self::assertFalse((new Inbox($this->folder))->put(null, true));
        self::assertSame('e', file_get_contents($this->folder . '/' . Inbox::DROPPED));
        self::assertFileDoesNotExist($this->folder . '/' . Inbox::FILE);
    }

    /** It would hold the lock for as long as it runs, and the reader could never delete the file. */
    public function test_a_program_the_application_starts_does_not_inherit_the_file(): void
    {
        $open = '';
        self::$beforeLock = static function () use (&$open): void {
            $open .= shell_exec('ls -l /proc/self/fd/ 2>/dev/null');
        };
        (new Inbox($this->folder))->put('{}', false);   // makes the folder
        (new Inbox($this->folder))->put('{}', false);
        self::assertSame(2, substr_count($open, 'total 0'));
        self::assertStringNotContainsString(Inbox::FILE, $open);
    }

    public function test_a_folder_that_cannot_be_used(): void
    {
        // A handler that turns every warning into an exception, as many applications have.
        set_error_handler(static fn (int $level, string $text) => throw new \ErrorException($text));
        try {
            self::assertFalse((new Inbox('/proc/lens'))->put('{}', true));
            self::assertFalse((new Inbox(__FILE__))->put('{}', true));
            self::assertFalse((new Inbox("/tmp/\0"))->put('{}', true));
            self::assertTrue((new Inbox($this->folder))->put('{}', true), 'It makes the folder itself.');
        } finally {
            restore_error_handler();
        }
    }

    public function test_it_says_once_that_it_cannot_write_and_never_that_it_is_full(): void
    {
        $code = 'require $argv[1]; $inbox = new Lens\Inbox($argv[2], (int) $argv[3]); $inbox->put("{}", false); $inbox->put("{}", false);';
        $say  = static fn (string $folder): string => (string) shell_exec(implode(' ', array_map(
            escapeshellarg(...),
            [PHP_BINARY, '-d', 'error_log=', '-r', $code, __DIR__ . '/../../../vendor/autoload.php', $folder, '0'],
        )) . ' 2>&1');
        self::assertSame(1, substr_count($say(__FILE__ . '/inbox'), 'Lens writes nothing: '));
        self::assertSame('', $say($this->folder));
        self::assertSame('mm', file_get_contents($this->folder . '/' . Inbox::DROPPED));
        file_put_contents($this->folder . '/' . Inbox::DROPPED, str_repeat('m', 1024 * 1024));
        self::assertSame('', $say($this->folder));
    }

    /** A limit on the size of files cuts a write short, as a full disk does, and needs no disk of its own. */
    public function test_a_write_that_is_cut_short_damages_no_other_message(): void
    {
        $inbox = new Inbox($this->folder);
        $inbox->put('{"before":1}', false);
        $result = $this->write("trap '' XFSZ; ulimit -f 8; exec \"$@\"", 'cut', 10, 50_000);
        self::assertGreaterThan(0, $result['lost']);
        $inbox->put('{"after":1}', false);

        $lines = $this->lines();
        self::assertSame('{"before":1}', $lines[0]);
        self::assertSame('{"after":1}', end($lines));
        self::assertCount(1, array_filter($lines, static fn (string $line): bool => json_decode($line) === null), 'Only the message that was cut short.');
        self::assertSame($result['lost'], filesize($this->folder . '/' . Inbox::DROPPED));
    }

    /** LENS_SMALL_DISK is a folder on a disk of about 256 KB; CI makes one. */
    public function test_a_full_disk(): void
    {
        $disk = getenv('LENS_SMALL_DISK');
        if ($disk === false) {
            self::markTestSkipped('Set LENS_SMALL_DISK to a folder on a very small disk.');
        }
        $this->folder = $disk . '/inbox';
        $results = $this->writeAtOnce(8, 100, 5000);
        self::assertGreaterThan(0, array_sum(array_column($results, 'lost')));

        $before = $this->lines();
        file_put_contents($this->folder . '/' . Inbox::FILE, implode("\n", array_slice($before, -5)));   // room again, and no newline at the end
        self::assertTrue((new Inbox($this->folder))->put('{"after":1}', false));
        self::assertSame('{"after":1}', $this->lines()[5]);

        $bad = array_filter($before, static fn (string $line): bool => json_decode($line) === null);
        // More when only the last newline did not fit: that message is complete after all.
        self::assertGreaterThanOrEqual(800 - array_sum(array_column($results, 'lost')), count($before) - count($bad), 'What was said to be kept is there, whole.');
    }

    public function test_many_writers_and_a_reader(): void
    {
        $seen = $bad = [];
        $read = function () use (&$seen, &$bad): void {
            foreach ($this->take() as $line) {
                $message = json_decode($line, true);
                if ($message === null || crc32($message['body']) !== $message['sum']) {
                    $bad[] = substr($line, 0, 80);
                } else {
                    $seen[$message['id']] = ($seen[$message['id']] ?? 0) + 1;
                }
            }
        };
        $results = $this->writeAtOnce(10, 3000, 100_000, $read);   // 60 MB, below the limit
        $read();

        self::assertSame(0, array_sum(array_column($results, 'lost')));
        self::assertSame([], $bad, 'torn');
        self::assertCount(30_000, $seen, 'lost');
        self::assertSame(30_000, array_sum($seen), 'doubled');
    }

    /** Too short a moment to hit by chance: the reader deletes the file after a writer opened it, before it has the lock. */
    public function test_a_message_never_goes_into_a_deleted_file(): void
    {
        $inbox = new Inbox($this->folder);
        $inbox->put('{"a":1}', false);
        $taken = [];
        self::$beforeLock = function () use (&$taken): void {
            if (count($taken) < 3) {
                $taken[] = $this->take();
            }
        };
        self::assertTrue($inbox->put('{"a":2}', false));
        self::assertSame([['{"a":1}'], [], []], $taken);
        self::assertSame(['{"a":2}'], $this->lines());
    }

    /** Between a writer's failed open and its next step another writer can make the folder. */
    public function test_many_writers_start_together_without_a_folder(): void
    {
        for ($round = 0; $round < 5; $round++) {
            $this->tearDown();
            $results = $this->writeAtOnce(12, 1, 100, null, microtime(true) + 0.15);
            self::assertSame(0, array_sum(array_column($results, 'lost')));
            self::assertCount(12, $this->lines());
        }
    }

    public function test_a_stopped_reader_does_not_slow_a_writer(): void
    {
        $inbox = new Inbox($this->folder);
        $inbox->put('{"a":1}', false);
        // Stopped at the worst moment: it took the file and holds the lock.
        rename($this->folder . '/' . Inbox::FILE, $this->folder . '/taken');
        $taken = fopen($this->folder . '/taken', 'r');
        self::assertTrue(flock($taken, LOCK_EX));
        $result = $this->write('exec "$@"', 'w', 500, 5000);
        self::assertSame(0, $result['lost']);
        self::assertLessThan(100, $result['slowest']);

        // A lock that should not be there costs the message, never time.
        $other = fopen($this->folder . '/' . Inbox::FILE, 'r');
        self::assertTrue(flock($other, LOCK_EX));
        $start = hrtime(true);
        self::assertFalse($inbox->put('{"a":2}', true));
        self::assertLessThan(100, (hrtime(true) - $start) / 1e6);
        self::assertSame('e', file_get_contents($this->folder . '/' . Inbox::DROPPED));
    }

    /** What the core does: rename, wait until no writer is in the file, read, delete. */
    private function take(): array
    {
        $taken = $this->folder . '/taken';
        if (! @rename($this->folder . '/' . Inbox::FILE, $taken)) {
            return [];
        }
        $file = fopen($taken, 'r');
        while (! flock($file, LOCK_EX | LOCK_NB)) {
            usleep(20);
        }
        $lines = $this->lines($taken);
        unlink($taken);
        fclose($file);

        return $lines;
    }

    /** @return list<string> without the empty ones, which the core skips */
    private function lines(?string $path = null): array
    {
        return array_values(array_filter(explode("\n", file_get_contents($path ?? $this->folder . '/' . Inbox::FILE)), static fn (string $line): bool => $line !== ''));
    }

    private function write(string $shell, string $name, int $count, int $longest): array
    {
        exec(implode(' ', array_map(escapeshellarg(...), ['sh', '-c', $shell, 'sh', PHP_BINARY, __DIR__ . '/writer.php', $this->folder, $name, $count, $longest])), $output);

        return json_decode(implode('', $output), true);
    }

    /** @return list<array> what each writer said */
    private function writeAtOnce(int $writers, int $count, int $longest, ?callable $meanwhile = null, float $startAt = 0): array
    {
        $processes = $pipes = [];
        for ($i = 0; $i < $writers; $i++) {
            $processes[] = proc_open([PHP_BINARY, __DIR__ . '/writer.php', $this->folder, "w{$i}", (string) $count, (string) $longest, (string) $startAt], [1 => ['pipe', 'w']], $pipes[$i]);
        }
        while (array_filter($processes, static fn ($process): bool => proc_get_status($process)['running']) !== []) {
            $meanwhile === null ? usleep(1000) : $meanwhile();
        }

        return array_map(static fn (array $pipe): array => json_decode(stream_get_contents($pipe[1]), true), $pipes);
    }
}
