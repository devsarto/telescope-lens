<?php

namespace Lens\Laravel\Program;

use Illuminate\Http\Client\Factory;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * The lensd that belongs to this version of the package. Its sum came with the package, through Composer, so whoever
 * can change the download cannot also change what it is compared with.
 */
final class Release
{
    public const SUMS = __DIR__ . '/../../lensd.sums';

    private const ADDRESS = 'https://github.com/devsarto/telescope-lens/releases/download/v%s/%s';

    /** What lensd takes on the disk, and a little more. */
    private const NEEDED_MB = 15;

    /** A download that was killed leaves its file. After this no download still writes to it. */
    private const OLD = 3600;

    private function __construct(
        public readonly string $file,
        public readonly string $version,
        private readonly string $sum,
    ) {}

    /** Null: there is none for this computer. */
    public static function for(string $system, string $machine, string $sums): ?self
    {
        $processor = match (strtolower($machine)) {
            'x86_64', 'amd64'  => 'amd64',
            'aarch64', 'arm64' => 'arm64',
            default            => null,
        };
        if ($system !== 'Linux' || $processor === null) {
            return null;
        }
        if (preg_match("/^([0-9a-f]{64})  (lensd-(\S+)-linux-{$processor})$/m", (string) file_get_contents($sums), $found) !== 1) {
            throw new RuntimeException("{$sums} is damaged. Install the package again: composer reinstall devsarto/telescope-lens");
        }

        return new self($found[2], $found[3], $found[1]);
    }

    public function address(): string
    {
        return sprintf(self::ADDRESS, $this->version, $this->file);
    }

    public function fits(string $file): bool
    {
        return is_file($file) && hash_equals($this->sum, (string) hash_file('sha256', $file));
    }

    /**
     * The program gets its name only when it is complete, right and runs. Until then an older one stays.
     *
     * @param string $from a file, or an address that begins with http
     */
    public function put(string $from, string $program): void
    {
        $this->removeOld($program);
        $free = disk_free_space(dirname($program));
        if ($free !== false && $free < self::NEEDED_MB << 20) {
            throw new RuntimeException('The disk of ' . dirname($program) . ' is almost full: ' . ($free >> 20) . ' MB free, and lensd needs ' . self::NEEDED_MB . ' MB. Make room and run this again.');
        }
        $new = $program . '.' . bin2hex(random_bytes(4)) . '.new';   // its own name: two can do this at the same time
        try {
            $this->fetch($from, $new);
            if (! $this->fits($new)) {
                throw new RuntimeException("{$from} is not lensd {$this->version} for this computer, or was changed: its SHA-256 sum is " . hash_file('sha256', $new) . ", and must be {$this->sum}. It was not installed.");
            }
            chmod($new, 0755);
            $this->tryOut($new);
            rename($new, $program);
        } finally {
            if (is_file($new)) {
                unlink($new);
            }
        }
    }

    /** Runs it once. */
    public function tryOut(string $program): void
    {
        if (! function_exists('proc_open')) {
            return;   // lens:install says so
        }
        $process = new Process([$program, '-version'], '/', timeout: 10);
        $process->run();
        if (trim($process->getOutput()) === "lensd {$this->version}") {
            return;
        }
        if (! is_executable($program)) {
            throw new RuntimeException('No program can run in ' . dirname($program) . ": its disk is probably mounted with \"noexec\". Choose a folder on another disk, which this user can write to, and run this again:\n  echo 'LENS_PROGRAM=/full/path/to/lensd' >> .env\n  php artisan config:clear\n  php artisan lens:install");
        }
        throw new RuntimeException("{$program} does not run: " . (trim($process->getErrorOutput() . $process->getOutput()) ?: 'exit code ' . $process->getExitCode()));
    }

    private function fetch(string $from, string $to): void
    {
        if (preg_match('~^https?://~i', $from) !== 1) {
            if (! is_file($from) || ! is_readable($from)) {
                throw new RuntimeException("{$from} is not a file this user can read.");
            }
            copy($from, $to);

            return;
        }
        // Not the application's own client: what it sets for its requests, such as a token, is not for this one.
        $response = (new Factory)->connectTimeout(10)->timeout(600)->sink($to)->get($from);
        $response->toPsrResponse()->getBody()->close();   // a file that is still open for writing cannot run
        if (! $response->successful()) {
            throw new RuntimeException("{$from} answered {$response->status()}.");
        }
    }

    private function removeOld(string $program): void
    {
        foreach (glob($program . '.*.new') ?: [] as $file) {
            if (filemtime($file) < time() - self::OLD) {
                unlink($file);
            }
        }
    }
}
