<?php

namespace Lens\Laravel\Console;

use Illuminate\Console\Command;
use Lens\Commit;
use Lens\Laravel\Browser\Settings;
use Lens\Laravel\More;
use Lens\Laravel\Program\Lensd;
use Lens\Laravel\Program\Processes;
use Lens\Laravel\Program\Release;
use Lens\Laravel\Program\Starter;
use Lens\Laravel\Program\WebServer;
use Symfony\Component\Console\Exception\MissingInputException;
use Throwable;

/** Safe to run again, and after each deploy: it changes only what is not right yet. */
final class InstallCommand extends Command
{
    use NamesUsers;

    protected $signature = 'lens:install
        {--from= : A file or an http address to take the program from, for a server that cannot reach GitHub}
        {--start-with= : Show how to keep it running with systemd, supervisor or scheduler; none asks nothing}
        {--path= : The folder of the application in that text, when a deploy changes it: /srv/shop/current}';

    protected $description = 'Get the Lens program, check this server, and restart Lens after an update';

    /** @param string $sums another file only in tests */
    public function __construct(private readonly string $sums = Release::SUMS)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        try {
            return $this->install(Lensd::current());
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function install(Lensd $lensd): int
    {
        $way = $this->option('start-with');
        if ($way !== null && ! in_array($way, [...Starter::WAYS, 'none'], true)) {
            $this->error('--start-with must be one of: ' . implode(', ', Starter::WAYS) . ', none.');

            return self::FAILURE;
        }
        $path = $this->option('path');
        if ($path !== null && ($path === '' || $path[0] !== '/' || ! is_file($path . '/artisan'))) {
            $this->error('--path must be the full path of the folder with the file "artisan".');

            return self::FAILURE;
        }
        $release = Release::for(PHP_OS_FAMILY, php_uname('m'), $this->sums);
        if ($release === null) {
            $this->error('The Lens program runs only on Linux, x86-64 or ARM64. This is ' . PHP_OS_FAMILY . ', ' . php_uname('m') . '.');
            $this->line('The application still records to ' . $lensd->inbox() . ', up to a limit. A lensd on a supported server with that folder can read it.');

            return self::FAILURE;
        }
        if (($problem = $lensd->problem()) !== null) {
            $owner = $this->otherOwner($lensd);
            if ($owner !== null) {
                $this->error("lensd runs here as {$owner}. Run this command as that user:");
                $this->line("  sudo -u {$owner} php artisan lens:install");
            } else {
                $this->error($problem);
                $this->sayHowToGetFolder();
            }
            $this->sayWithoutSudo('lens:install');

            return self::FAILURE;
        }
        $this->protectFolder($lensd);
        if (! $this->putProgram($release, $lensd)) {
            return self::FAILURE;
        }
        $this->checkRecording();
        $this->checkCommit();
        $this->checkWebServer($lensd);
        $this->checkFunctions();
        $isRunning = $this->restart($lensd);
        if ($way === null && ! $isRunning) {
            $way = $this->askHow();
        }
        if (in_array($way, Starter::WAYS, true)) {
            $this->showHow($way, $path);
        } elseif (! $isRunning) {
            $this->line('To try it now: php artisan lens:start');
        }
        $this->sayWhereDashboardIs($lensd);
        $this->sayAboutBrowsers(Settings::current());

        return self::SUCCESS;
    }

    private function putProgram(Release $release, Lensd $lensd): bool
    {
        $program = $lensd->program();
        if (! is_dir(dirname($program)) || ! is_writable(dirname($program))) {
            $this->error('This user cannot write to ' . dirname($program) . ', where the program belongs. Make that folder for this user, or choose another with LENS_PROGRAM in .env.');

            return false;
        }
        if ($release->fits($program)) {
            if (! is_executable($program)) {
                chmod($program, 0755);
            }
            $release->tryOut($program);
            $this->info("lensd {$release->version} is installed: {$program}");

            return true;
        }
        $from = $this->option('from') ?: $release->address();
        $this->line("Getting lensd {$release->version} from {$from}");
        try {
            $release->put($from, $program);
        } catch (Throwable $e) {
            $this->error($e->getMessage());
            if (! $this->option('from')) {
                $this->sayHowWithoutDownload($release);
            }

            return false;
        }
        $this->info("lensd {$release->version} was installed, and its SHA-256 sum is right: {$program}");

        return true;
    }

    private function sayHowWithoutDownload(Release $release): void
    {
        if (str_ends_with($release->version, '-dev')) {
            $this->line('This version of the package is in development, and no program was published for it. Build it from the same source with release/build.sh, copy the lensd.sums it makes to ' . realpath(Release::SUMS) . ', and run:');
        } else {
            $this->line('If this server cannot reach GitHub, download that file elsewhere, copy it here, and run:');
        }
        $this->line("  php artisan lens:install --from=/path/to/{$release->file}");
    }

    /**
     * In Laravel's own storage folder nothing keeps the inbox and the database out of Git, and they can hold personal
     * data. And who can write in that folder could put another program in the place of lensd: only the inbox is shared.
     */
    private function protectFolder(Lensd $lensd): void
    {
        $folder = dirname($lensd->inbox());
        if ($folder !== realpath(storage_path('lens'))) {
            return;
        }
        if (! file_exists($folder . '/.gitignore')) {
            file_put_contents($folder . '/.gitignore', "*\n");
        }
        if (fileowner($folder) === $this->me()) {
            chmod($folder, fileperms($folder) & 07755);
        }
    }

    /** The user of a lensd that runs, when it is another one. Without its folder that lensd could not start again. */
    private function otherOwner(Lensd $lensd): ?string
    {
        $process = $lensd->process();
        $user    = $process === null ? null : Processes::rights($process)['user'] ?? null;

        return $user === null || $user === $this->me() ? null : $this->user($user);
    }

    /** On a server that is in use, a page is often recorded before this command runs: the folder is the web server's then. */
    private function sayHowToGetFolder(): void
    {
        $inbox = storage_path('lens/inbox');
        if ($this->me() === 0 || config('lens.inbox') !== $inbox) {
            return;
        }
        for ($place = $inbox; ! is_dir($place); $place = dirname($place));
        if (! is_writable($place) && filegroup($place) !== 0) {
            $this->line('If lensd is to run as ' . $this->user(fileowner($place)) . ', run this command as that user. If it is to run as ' . $this->user($this->me()) . ':');
            $this->line('  sudo mkdir -p ' . escapeshellarg($inbox) . ' && ' . $this->share($inbox, filegroup($place)));
        }
    }

    private function checkRecording(): void
    {
        if (! config('lens.enabled')) {
            $this->warn('Lens is off: the application records nothing. To turn it on, set LENS_ENABLED=true in .env.');
        }
        $unknown = array_diff((array) config('lens.send'), [...More::CHOICES, 'all']);
        if ($unknown !== []) {
            $this->warn('LENS_SEND has names that mean nothing to Lens: ' . implode(', ', $unknown) . '. It knows: ' . implode(', ', More::CHOICES) . ', all.');
        }
        if ($this->laravel->configurationIsCached()) {
            $this->line('The configuration is cached. After a change in .env run: php artisan config:cache');
        }
    }

    /** An error that was stored without its commit never gets it. */
    private function checkCommit(): void
    {
        $base    = $this->laravel->basePath();
        $release = (string) config('lens.release');
        $commit  = Commit::isHash($release) ? $release : Commit::of($base);
        if ($commit !== null) {
            $this->info('Errors are stored with the Git commit of the application' . ($release === '' || $release === $commit ? '' : " and release {$release}") . ": {$commit}");
            if ($release !== $commit && file_exists($base . '/.git')) {
                $this->line("The web server's user must be able to read {$base}/.git too, or its errors have no commit.");
            }

            return;
        }
        $this->warn("No Git commit was found in {$base}, so errors do not say which one they came from. Let each deploy or image build write what \"git rev-parse HEAD\" prints to this file:");
        $this->line("  {$base}/REVISION");
        $this->line('Or set LENS_RELEASE to it. After a deploy, restart schedule:work then: it hands the old one to its commands.');
    }

    private function checkWebServer(Lensd $lensd): void
    {
        $inbox = $lensd->inbox();
        $found = WebServer::found($this->laravel->basePath());
        if ($found === []) {
            $this->warn('No PHP that answers web requests was seen running here, so this could not be checked: the user it runs as must be able to write to');
            $this->line("  {$inbox}");
            $this->line('That folder belongs to ' . $this->user(fileowner($inbox)) . '. Run this command again while the web server runs, to check it.');
        }
        $me = Processes::rights(getmypid());
        foreach ($found as $one) {
            $user    = $this->user($one['user']);
            $blocked = WebServer::blockedAt($inbox, $one, toWrite: true);
            if ($one['user'] === 0 && $one['name'] === 'frankenphp' && fileowner($inbox) !== 0) {
                $this->warn("frankenphp runs as root with threads. Lens then writes nothing, because it cannot become the owner of {$inbox}. Run frankenphp as " . $this->user(fileowner($inbox)) . '.');
            } elseif ($blocked !== null) {
                $this->warn("{$one['name']} runs as {$user}, which cannot use {$blocked}. If it serves this application, its requests are not recorded. To put it right:");
                $isOurs = in_array($blocked, [dirname($inbox), $inbox], true);
                $this->line('  ' . ($isOurs ? $this->share($inbox, $one['groups'][0]) : 'sudo chmod o+x ' . escapeshellarg($blocked)));
            } elseif (! WebServer::isReadBy($inbox, $one, $me)) {
                $this->warn("{$one['name']} runs as {$user}, which can write to the inbox, but " . $this->user($me['user']) . ' cannot read what it writes. If it serves this application, its requests do not reach lensd. To put it right:');
                $this->line('  ' . $this->share($inbox, $one['groups'][0]));
            } else {
                $this->info("{$one['name']} runs as {$user}, which can write to the inbox.");
            }
        }
    }

    /** This user gets the folder, and the web server only the inbox in it, through its group: see protectFolder(). */
    private function share(string $inbox, int $group): string
    {
        $isMember = in_array($group, Processes::rights(getmypid())['groups'], true);
        [$folder, $inbox, $name, $me] = array_map(escapeshellarg(...), [dirname($inbox), $inbox, $this->group($group), $this->user($this->me())]);

        return ($isMember ? '' : "sudo usermod -aG {$name} {$me} && ")
            . "sudo chown {$me}:{$name} {$folder} && sudo chmod u+rwx,g+x {$folder}"
            . " && sudo chown -R {$me}:{$name} {$inbox} && sudo chmod -R ug+rwX {$inbox} && sudo chmod g+s {$inbox}"
            . "\n  Then " . ($isMember ? '' : 'log in again, so that the new group counts, and ') . 'run this command again.';
    }

    private function checkFunctions(): void
    {
        foreach ([
            'proc_open'  => 'Without it this command could not run lensd once to try it, and "lens:start --background" and lens:user do not work.',
            'pcntl_exec' => 'Without it "lens:start" works, but a PHP stays in memory beside lensd.',
            'posix_kill' => 'Without it this command cannot restart lensd after an update.',
        ] as $function => $why) {
            if (function_exists($function)) {
                continue;
            }
            $extension = strtok($function, '_');
            if ($extension !== 'proc' && ! extension_loaded($extension)) {
                $this->warn("PHP has no {$extension} extension. {$why} Install it with your system's packages. In an official PHP image: docker-php-ext-install {$extension}");
            } else {
                $this->warn("{$function} is turned off in PHP. {$why} Take it out of disable_functions; this shows the file:");
                $this->line('  php --ini && grep -rn disable_functions ' . escapeshellarg(dirname(php_ini_loaded_file() ?: '/etc/php/php.ini')));
            }
        }
    }

    /** @return bool whether lensd runs */
    private function restart(Lensd $lensd): bool
    {
        $process = $lensd->process();
        if ($process === null) {
            $isRunning = $lensd->isRunning();
            if ($isRunning) {
                $this->warn('lensd runs, but not where this command can see it, such as in another container. After an update, restart it there.');
            }

            return $isRunning;
        }
        if ($lensd->isCurrent($process)) {
            $this->info("lensd runs, as process {$process}.");

            return true;
        }
        if (! $lensd->stop($process)) {
            $owner = $this->user((int) fileowner("/proc/{$process}"));
            $this->warn("lensd runs as process {$process} of {$owner}, and is older than what is installed now or has other settings. This command could not stop it. What starts it starts it again after:");
            $this->line("  sudo kill {$process}");

            return true;
        }
        if ($lensd->comesBack()) {
            $this->info('lensd was restarted, with the program and the settings of now.');
        } else {
            $this->warn('The old lensd was stopped. With the scheduler the new one starts within a minute. If nothing starts it, run this to see how: php artisan lens:install --start-with=systemd');
        }

        return true;
    }

    private function askHow(): string
    {
        $this->newLine();
        if ($this->input->isInteractive()) {
            try {
                return $this->choice('lensd does not run yet. What should keep it running? Nothing is changed: you get the text to use', [...Starter::WAYS, 'none']);
            } catch (MissingInputException) {
                // no terminal, though nobody said --no-interaction
            }
        }
        $this->line('lensd does not run yet. To see how to keep it running: php artisan lens:install --start-with=systemd (or supervisor, or scheduler)');

        return 'none';
    }

    private function showHow(string $way, ?string $path): void
    {
        $base = $this->laravel->basePath();
        $path ??= Starter::stablePath($base);
        if ($path === null) {
            $this->warn("{$base} looks like one release of many, and no link to it was found. If a deploy changes this folder, run this again with --path=/the/link/to/the/newest");
        }
        $this->newLine();
        $this->line((new Starter($path ?? $base, $this->user($this->me())))->text($way));
        $this->newLine();
        $this->line('After each deploy run, as ' . $this->user($this->me()) . ': php artisan lens:install --no-interaction');
    }

    /** Whether somebody can log in already is in lensd's database: the second line is right in both cases. */
    private function sayWhereDashboardIs(Lensd $lensd): void
    {
        if (($address = $lensd->dashboard()) !== null) {
            $this->newLine();
            if (($problem = $lensd->dashboardProblem()) !== null) {
                $this->warn($problem);
            } else {
                $this->info("The dashboard, while lensd runs: {$address}");
            }
            $this->line('To add a person who can log in, or to change a password: php artisan lens:user you@example.com');
        }
    }

    private function sayAboutBrowsers(Settings $settings): void
    {
        if (! $settings->isWanted()) {
            $this->line('For errors from browsers too, set LENS_BROWSER=true in .env and run this command again.');
        } elseif (($problem = $settings->problem()) !== null) {
            $this->warn("Errors from browsers are not taken. {$problem}");
        } else {
            $this->line('Errors from browsers are on. To see what they still need, and to test them: php artisan lens:browser');
        }
    }

    private function group(int $id): string
    {
        return (function_exists('posix_getgrgid') ? posix_getgrgid($id)['name'] ?? null : null) ?? (string) $id;
    }
}
