<?php

namespace Lens\Laravel\Program;

use Lens\Inbox;
use Lens\Laravel\Browser\Settings;
use Symfony\Component\Process\Process;

/** The Lens program on this server: with which settings it runs, whether it runs, starting and stopping it. */
final class Lensd
{
    /** Past this the log of a lensd in the background begins again. */
    private const LOG_LIMIT = 1024 * 1024;

    /** Where lensd shows the dashboard when nothing else is set. */
    private const WEB_ADDRESS = '127.0.0.1:4880';

    private const SIGTERM = 15;   // PHP knows the name only with pcntl

    /** @param array<string, mixed> $config config/lens.php */
    public function __construct(private readonly array $config, private readonly ?Settings $browser = null) {}

    /** As this application is set up. */
    public static function current(): self
    {
        $config = config('lens');

        return new self(['repository' => ($config['repository'] ?? null) ?: Repository::of(base_path())] + $config, Settings::current());
    }

    /** In words, why this process cannot run it with these settings, or null. Makes the folder of the inbox. */
    public function problem(): ?string
    {
        foreach (['inbox' => 'LENS_INBOX', 'database' => 'LENS_DATABASE', 'program' => 'LENS_PROGRAM'] as $key => $name) {
            $path = (string) ($this->config[$key] ?? '');
            if ($path !== '' && $path[0] !== '/') {
                return "{$name} is \"{$path}\". It must be a full path, one that begins with \"/\": the web server and artisan run in different folders.";
            }
        }
        $web = (string) ($this->config['web_address'] ?? '');
        if (! in_array($web, ['', 'off'], true) && preg_match('~^[^/\s]*:\d+$~', $web) !== 1) {
            return "LENS_WEB_ADDRESS is \"{$web}\". It must be an address and a port, such as 127.0.0.1:4881, or off.";
        }
        $url = (string) ($this->config['web_url'] ?? '');
        if ($url !== '' && preg_match('~^https?://[\pL\d._-]+(:\d+)?/?$~Du', $url) !== 1) {
            return "LENS_WEB_URL is \"{$url}\". It must be like https://lens.example.com, with nothing after the name and the port.";
        }
        $code = (string) ($this->config['repository'] ?? '');
        if ($code !== '' && ! Repository::isPage($code)) {
            return "LENS_REPOSITORY is \"{$code}\". It must be the page of the repository, such as https://github.com/acme/shop, without a user or a password.";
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
        $inbox = $this->config['inbox'];

        // A user who may not look into the folder around it can still see where that one is.
        return realpath($inbox) ?: (realpath(dirname($inbox)) ?: dirname($inbox)) . '/' . basename($inbox);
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

    /** Who has to run it: the user who installed it, until there is a database. */
    public function owner(): int
    {
        return (int) fileowner(is_file($this->database()) ? $this->database() : $this->program());
    }

    /** Its address for a browser on this server. Null: it is turned off. */
    public function dashboard(): ?string
    {
        $address = (string) ($this->config['web_address'] ?? '') ?: self::WEB_ADDRESS;

        return $address === 'off' ? null : 'http://' . preg_replace('~^(0\.0\.0\.0|\[::])?:~', '127.0.0.1:', $address);
    }

    /** In words, why the dashboard is not there although lensd runs or could run, and what to do. Null: it is, or nobody can tell. */
    public function dashboardProblem(): ?string
    {
        $address = substr((string) $this->dashboard(), strlen('http://'));
        $process = $this->process();
        if ($address === '' || ($process === null && $this->isRunning())) {
            return null;   // turned off, or lensd is in another container
        }
        $port = (int) substr(strrchr($address, ':'), 1);
        if ($process !== null) {
            $hasPort = self::waitUntil(3, static fn (): bool => Processes::listens($process, $port) !== false);   // it can have begun just now
            $why     = 'another program uses that port, or lensd may not';
        } else {
            $socket  = @stream_socket_server("tcp://{$address}", $code, $why);
            $hasPort = $socket !== false;
        }

        return $hasPort ? null : "The dashboard cannot be at {$address}: {$why}. lensd records without it. Choose another port in .env, such as LENS_WEB_ADDRESS=127.0.0.1:" . ($port + 1) . ', and run: php artisan lens:install';
    }

    /** @return list<string> what is not set is left to lensd */
    public function command(): array
    {
        $command = [$this->program(), '-inbox', $this->inbox(), '-db', $this->database()];
        foreach (['port' => ['-port', ''], 'web_url' => ['-web-url', ''], 'repository' => ['-repository', ''], 'memory_mb' => ['-memory-mb', ''], 'keep_hours' => ['-keep', 'h']] as $key => [$flag, $unit]) {
            if (($value = (string) ($this->config[$key] ?? '')) !== '') {
                array_push($command, $flag, $value . $unit);
            }
        }
        if (($web = (string) ($this->config['web_address'] ?? '')) !== '') {
            $command[] = '-web-address=' . ($web === 'off' ? '' : $web);   // in one word: see Processes::words()
        }

        return [...$command, ...$this->browser?->flags() ?? []];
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
        return $this->become($this->command());
    }

    /** The same for an assistant, which speaks with it over standard input and output. */
    public function answerAssistant(bool $mayResolve): int
    {
        return $this->become([$this->program(), 'mcp', '-db', $this->database(), ...$mayResolve ? ['-allow-resolve'] : []]);
    }

    /** @param list<string> $command */
    private function become(array $command): int
    {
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

    /** False for one from before the dashboard. That one would take "lensd user" for "lensd", and start. */
    public function hasUsers(): bool
    {
        $help = new Process([$this->program(), '-h'], '/', timeout: 10);
        $help->run();

        return str_contains($help->getErrorOutput() . $help->getOutput(), '-web-address');
    }

    /**
     * Adds a person, or changes the password. lensd asks for it on this terminal, or reads it from what is piped to this
     * process. It says itself what it did or what is wrong.
     */
    public function setPassword(string $email): int
    {
        $database = $this->database();
        if (! file_exists($database)) {
            // lensd takes a path without a file for a mistake. An empty file becomes its database.
            $umask = umask(0077);
            touch($database);
            umask($umask);
        }

        return proc_close(proc_open([$this->program(), 'user', '-db', $database, '--', $email], [STDIN, STDOUT, STDERR], $pipes, '/', []));
    }

    private static function waitUntil(int $seconds, callable $isTrue): bool
    {
        for ($end = microtime(true) + $seconds; ! ($is = $isTrue()) && microtime(true) < $end;) {
            usleep(50_000);
        }

        return $is;
    }
}
