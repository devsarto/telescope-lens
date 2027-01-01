<?php

namespace Lens\Laravel\Program;

use Lens\Inbox;

/** The Lens program on this server: with which settings it runs, whether it runs, starting and stopping it. */
final class Lensd
{
    /** Past this the log of a lensd in the background begins again. */
    private const LOG_LIMIT = 1024 * 1024;

    private const SIGTERM = 15;   // PHP knows the name only with pcntl

    /** @param array<string, mixed> $config config/lens.php */
    public function __construct(private readonly array $config) {}

    /** In words, why this process cannot run it with these settings, or null. Makes the folder of the inbox. */
    public function problem(): ?string
    {
        foreach (['inbox' => 'LENS_INBOX', 'database' => 'LENS_DATABASE', 'program' => 'LENS_PROGRAM'] as $key => $name) {
            $path = (string) ($this->config[$key] ?? '');
            if ($path !== '' && $path[0] !== '/') {
                return "{$name} is \"{$path}\". It must be a full path, one that begins with \"/\": the web server and artisan run in different folders.";
            }
        }
        if (($problem = (new Inbox($this->config['inbox']))->problem()) !== null) {
            return $problem;
        }
        $folder = dirname($this->database());

        return is_writable($folder) ? null : "This user cannot write to {$folder}, where the database belongs. Choose another place with LENS_DATABASE in .env, or an inbox in a folder of its own, such as /var/lib/lens/inbox.";
    }

    /** Without links: a deploy changes where they lead, and later deletes the release they led to. */
    public function inbox(): string
    {
        return realpath($this->config['inbox']) ?: $this->config['inbox'];
    }

    public function database(): string
    {
        return ($this->config['database'] ?? '') ?: dirname($this->inbox()) . '/lens.sqlite';
    }

    public function program(): string
    {
        return ($this->config['program'] ?? '') ?: dirname($this->inbox()) . '/lensd';
    }

    public function log(): string
    {
        return dirname($this->database()) . '/lensd.log';
    }

    /** @return list<string> what is not set is left to lensd */
    public function command(): array
    {
        $command = [$this->program(), '-inbox', $this->inbox(), '-db', $this->database()];
        foreach (['port' => ['-port', ''], 'memory_mb' => ['-memory-mb', ''], 'keep_hours' => ['-keep', 'h']] as $key => [$flag, $unit]) {
            if (($value = (string) ($this->config[$key] ?? '')) !== '') {
                array_push($command, $flag, $value . $unit);
            }
        }

        return $command;
    }

    /** Also when it runs as another user: lensd keeps a lock on the folder for as long as it runs. */
    public function isRunning(): bool
    {
        $folder = fopen($this->inbox(), 'r');

        return $folder !== false && ! flock($folder, LOCK_SH | LOCK_NB);
    }

    /** Its process on this inbox. Null: none, or one in another container. */
    public function process(): ?int
    {
        foreach (Processes::all() as $id => $words) {
            $at = array_search('-inbox', $words, true);
            if (basename($words[0]) === 'lensd' && $at !== false && ($words[$at + 1] ?? null) === $this->inbox()) {
                return $id;
            }
        }

        return null;
    }

    /** Whether that process is the program that is installed now, with the settings of now. */
    public function isCurrent(int $process): bool
    {
        clearstatcache();
        $runs      = @stat("/proc/{$process}/exe");   // of another user: not readable
        $installed = stat($this->program());

        return $runs !== false && [$runs['dev'], $runs['ino']] === [$installed['dev'], $installed['ino']]
            && Processes::words($process) === $this->command()
            && $this->canReadInbox($process);
    }

    /** A process keeps the groups it began with. Without the one of the inbox it cannot read what the web server writes. */
    private function canReadInbox(int $process): bool
    {
        $group = filegroup($this->inbox());

        return in_array($group, Processes::rights($process)['groups'] ?? [], true)
            || ! in_array($group, Processes::rights(getmypid())['groups'], true);
    }

    /** False: it still runs, for example because it belongs to another user. */
    public function stop(int $process): bool
    {
        if (! function_exists('posix_kill') || ! posix_kill($process, self::SIGTERM)) {
            return false;
        }

        return self::waitUntil(10, fn (): bool => $this->process() !== $process);
    }

    /** Waits for what keeps it running to start it again. */
    public function comesBack(): bool
    {
        return self::waitUntil(8, fn (): bool => $this->process() !== null);
    }

    /**
     * This process becomes lensd, so that no PHP stays in memory. Without pcntl PHP waits for it.
     *
     * lensd does not get the environment: it needs none of the application's secrets.
     *
     * @return int the exit code, when it could not start or PHP waited
     */
    public function run(): int
    {
        $command = $this->command();
        chdir('/');   // not in a release that a later deploy deletes
        if (function_exists('pcntl_exec')) {
            pcntl_exec($command[0], array_slice($command, 1), []);

            return 1;   // it only comes back when it failed, with a warning that says why
        }

        return proc_close(proc_open($command, [STDIN, STDOUT, STDERR], $pipes, '/', []));
    }

    /** Starts it on its own, so that it goes on when this process ends. False: it did not start or stopped at once. */
    public function runInBackground(): bool
    {
        $log  = $this->log();
        $mode = is_file($log) && filesize($log) > self::LOG_LIMIT ? '>' : '>>';
        // setsid: a signal for whatever ran this, such as Ctrl+C, is not for lensd. Some small systems do not have it.
        $script = 'log=$1; shift; umask 077; $(command -v setsid || echo nohup) "$@" < /dev/null ' . $mode . ' "$log" 2>&1 &';
        proc_close(proc_open(['/bin/sh', '-c', $script, 'sh', $log, ...$this->command()], [], $pipes, '/', []));
        if (! self::waitUntil(3, fn (): bool => $this->process() !== null)) {
            return false;
        }
        usleep(500_000);   // a wrong setting or a taken lock ends it in this time

        return $this->process() !== null;
    }

    private static function waitUntil(int $seconds, callable $isTrue): bool
    {
        for ($end = microtime(true) + $seconds; ! ($is = $isTrue()) && microtime(true) < $end;) {
            usleep(50_000);
        }

        return $is;
    }
}
