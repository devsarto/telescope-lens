<?php

namespace Lens\Laravel\Tests;

use Lens\Laravel\Console\InstallCommand;
use Lens\Laravel\Program\Lensd;
use Lens\Laravel\Program\Processes;
use Lens\Laravel\Program\Release;
use Lens\Laravel\Program\Repository;
use Lens\Laravel\Program\Starter;
use Lens\Laravel\Program\WebServer;
use Lens\Laravel\Recorder;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;

/** With a small script in the place of lensd. The real one is started in real-app/install.sh. */
final class InstallTest extends TestCase
{
    private const PROGRAM = "#!/bin/sh\necho 'lensd 9.9.9'\n";

    private string $folder;

    /** @var resource|null */
    private $server = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = $this->inbox;   // deleted after the test
        mkdir($this->folder);
        config(['lens.inbox' => $this->folder . '/lens/inbox']);
        file_put_contents($this->folder . '/right', self::PROGRAM);
        $this->useProgram(self::PROGRAM);
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        parent::tearDown();
    }

    public function test_it_installs_once(): void
    {
        $this->installs("{$this->folder}/right")->expectsOutputToContain('SHA-256 sum is right')->assertSuccessful()->run();
        $program = "{$this->folder}/lens/lensd";
        self::assertSame(self::PROGRAM, file_get_contents($program));
        self::assertSame(0755, fileperms($program) & 0777);
        $before = stat($program);

        // Now from nowhere: there is nothing to get.
        $this->installs('/not/there')->expectsOutputToContain('is installed')->assertSuccessful()->run();
        clearstatcache();
        self::assertSame($before, stat($program));

        chmod($program, 0600);
        $this->installs('/not/there')->assertSuccessful()->run();
        clearstatcache();
        self::assertTrue(is_executable($program));
        self::assertSame(['inbox', 'lensd'], $this->files());
    }

    public function test_it_replaces_an_older_one_and_cleans_up(): void
    {
        mkdir("{$this->folder}/lens");
        file_put_contents("{$this->folder}/lens/lensd", 'an older one');
        touch("{$this->folder}/lens/lensd.1.new", time() - 7200);   // of a download that was killed
        touch("{$this->folder}/lens/lensd.2.new");                  // of one that may still go on
        $this->installs($this->serve() . '/moved')->assertSuccessful()->run();
        self::assertSame(self::PROGRAM, file_get_contents("{$this->folder}/lens/lensd"));
        self::assertSame(['inbox', 'lensd', 'lensd.2.new'], $this->files());
    }

    /** @return iterable<array{string, string}> */
    public static function wrong(): iterable
    {
        yield 'changed'      => ['/changed', 'or was changed: its SHA-256 sum is'];
        yield 'broken'       => ['/broken', 'cURL error 18'];
        yield 'not there'    => ['/missing', 'answered 404'];
        yield 'not a server' => ['', 'Failed to connect'];
        yield 'no file'      => ['file', 'is not a file this user can read'];
    }

    #[DataProvider('wrong')]
    public function test_what_goes_wrong_leaves_the_older_one(string $path, string $says): void
    {
        mkdir("{$this->folder}/lens");
        file_put_contents("{$this->folder}/lens/lensd", 'an older one');
        $from = match ($path) {
            'file'  => '/not/there',
            ''      => 'http://127.0.0.1:1/',
            default => $this->serve() . $path,
        };
        $this->installs($from)->expectsOutputToContain($says)->assertFailed()->run();
        self::assertSame('an older one', file_get_contents("{$this->folder}/lens/lensd"));
        self::assertSame(['inbox', 'lensd'], $this->files());
    }

    public function test_a_program_that_does_not_run_is_not_installed(): void
    {
        file_put_contents("{$this->folder}/right", $broken = "#!/bin/sh\necho 'no such library' >&2; exit 3\n");
        $this->useProgram($broken);
        $this->installs("{$this->folder}/right")->expectsOutputToContain('does not run: no such library')->assertFailed()->run();
        self::assertSame(['inbox'], $this->files());
    }

    public function test_it_asks_with_nothing_chosen_beforehand(): void
    {
        $question = 'lensd does not run yet. What should keep it running? Nothing is changed: you get the text to use';
        $this->artisan('lens:install', ['--from' => "{$this->folder}/right"])
            ->expectsChoice($question, 'scheduler', ['systemd', 'supervisor', 'scheduler', 'none'])
            ->expectsOutputToContain("Schedule::command('lens:start --background')")
            ->assertSuccessful()->run();
        $this->artisan('lens:install')->expectsChoice($question, 'none', ['systemd', 'supervisor', 'scheduler', 'none'])
            ->expectsOutputToContain('php artisan lens:start')->assertSuccessful()->run();
        $this->installs('')->expectsOutputToContain('--start-with=systemd')->assertSuccessful()->run();
        $this->artisan('lens:install', ['--start-with' => 'none'])->expectsOutputToContain('php artisan lens:start')->assertSuccessful()->run();
        $this->artisan('lens:install', ['--start-with' => 'cron'])->expectsOutputToContain('must be one of')->assertFailed()->run();
        $this->artisan('lens:install', ['--path' => 'here'])->expectsOutputToContain('--path must be')->assertFailed()->run();
    }

    public function test_it_says_which_commit_it_found(): void
    {
        $commit = '3f2a91c0b7de4856a1c09e7f5b3d2468ace01357';
        $this->app->setBasePath($this->folder);
        $this->installs("{$this->folder}/right")->expectsOutputToContain("{$this->folder}/REVISION")->assertSuccessful()->run();
        file_put_contents("{$this->folder}/REVISION", $commit);
        $this->installs('')->expectsOutputToContain("the Git commit of the application: {$commit}")->doesntExpectOutputToContain('must be able to read')->assertSuccessful()->run();
        config(['lens.release' => '1.4.0']);
        $this->installs('')->expectsOutputToContain("and release 1.4.0: {$commit}")->assertSuccessful()->run();
        mkdir("{$this->folder}/.git");
        file_put_contents("{$this->folder}/.git/HEAD", $commit);
        $this->installs('')->expectsOutputToContain("user must be able to read {$this->folder}/.git")->assertSuccessful()->run();
    }

    public function test_it_ends_with_the_dashboard(): void
    {
        $this->installs("{$this->folder}/right")
            ->expectsOutputToContain('http://127.0.0.1:4880')
            ->expectsOutputToContain('php artisan lens:user you@example.com')
            ->assertSuccessful()->run();
        config(['lens.web_address' => 'off']);
        $this->installs('')->doesntExpectOutputToContain('dashboard')->assertSuccessful()->run();
    }

    public function test_a_port_that_another_program_has_is_told(): void
    {
        $other   = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($other, false);
        $port    = (int) substr(strrchr($address, ':'), 1);
        config(['lens.web_address' => $address]);
        self::assertTrue(Processes::listens(getmypid(), $port));
        $this->installs("{$this->folder}/right")
            ->expectsOutputToContain("cannot be at {$address}: Address already in use")
            ->doesntExpectOutputToContain('while lensd runs')
            ->assertSuccessful()->run();
        fclose($other);
        self::assertFalse(Processes::listens(getmypid(), $port));
        $this->installs('')->expectsOutputToContain("while lensd runs: http://{$address}")->assertSuccessful()->run();
    }

    public function test_settings_that_cannot_work_are_told(): void
    {
        config(['lens.inbox' => 'storage/lens/inbox']);
        $this->installs('')->expectsOutputToContain('must be a full path')->assertFailed()->run();
        $this->artisan('lens:start')->expectsOutputToContain('must be a full path')->assertFailed()->run();

        foreach (['lens.example.com', 'https://example.com/lens', 'https://lens.example.com?a', 'https://me:word@example.com', 'https://host:abc', 'https://::1', 'https://host:'] as $url) {   // lensd would stop at once
            config(['lens.inbox' => $this->folder . '/lens/inbox', 'lens.web_url' => $url]);
            $this->installs('')->expectsOutputToContain('LENS_WEB_URL')->assertFailed()->run();
        }
        config(['lens.web_url' => 'https://lens.example.com:8443/', 'lens.program' => '/not/there/lensd']);
        $this->installs("{$this->folder}/right")->expectsOutputToContain('LENS_PROGRAM')->assertFailed()->run();
        $this->artisan('lens:start')->expectsOutputToContain('php artisan lens:install')->assertFailed()->run();
    }

    public function test_a_choice_that_does_not_exist_is_told(): void
    {
        config(['lens.send' => ['headers', 'header']]);
        $this->installs("{$this->folder}/right")->expectsOutputToContain('mean nothing to Lens: header. It knows: headers,')->assertSuccessful()->run();
        config(['lens.send' => ['headers', 'all']]);
        $this->installs('')->doesntExpectOutputToContain('mean nothing to Lens')->assertSuccessful()->run();
    }

    public function test_only_two_kinds_of_computer(): void
    {
        self::assertStringEndsWith('-linux-amd64', Release::for('Linux', 'x86_64', Release::SUMS)->file);
        self::assertStringEndsWith('-linux-arm64', Release::for('Linux', 'aarch64', Release::SUMS)->file);
        foreach ([['Darwin', 'arm64'], ['Windows', 'AMD64'], ['Linux', 'i686'], ['Linux', 'armv7l'], ['Linux', 'riscv64']] as [$system, $machine]) {
            self::assertNull(Release::for($system, $machine, Release::SUMS));
        }
    }

    public function test_the_package_and_the_program_have_one_version(): void
    {
        $release = Release::for('Linux', 'x86_64', Release::SUMS);
        self::assertSame((new ReflectionClass(Recorder::class))->getConstant('SDK')['version'], $release->version);
        self::assertSame("https://github.com/devsarto/sarto-lens/releases/download/v{$release->version}/{$release->file}", $release->address());
    }

    public function test_lensd_gets_the_settings(): void
    {
        mkdir("{$this->folder}/real/inbox", recursive: true);
        symlink("{$this->folder}/real", "{$this->folder}/link");
        $real = realpath($this->folder) . '/real';
        self::assertSame(["$real/lensd", '-inbox', "$real/inbox", '-db', "$real/lens.sqlite"], (new Lensd(['inbox' => "{$this->folder}/link/inbox"]))->command());
        self::assertSame(['/p', '-inbox', "$real/inbox", '-db', '/d', '-port', '0', '-web-url', 'https://lens.test', '-repository', 'https://github.com/acme/shop', '-memory-mb', '32', '-keep', '24h'],
            (new Lensd(['inbox' => "$real/inbox", 'program' => '/p', 'database' => '/d', 'port' => 0, 'web_url' => 'https://lens.test', 'repository' => 'https://github.com/acme/shop', 'memory_mb' => '32', 'keep_hours' => 24]))->command());
    }

    public function test_the_page_of_the_repository_comes_from_git_without_its_password(): void
    {
        mkdir("{$this->folder}/app/.git", recursive: true);
        self::assertNull(Repository::of("{$this->folder}/app"));
        foreach ([
            'git@github.com:acme/shop.git'                     => 'https://github.com/acme/shop',
            'ssh://git@gitlab.acme.test:2222/web/team/shop.git' => 'https://gitlab.acme.test/web/team/shop',
            'https://jane:a-token@github.com/acme/shop.git'    => 'https://github.com/acme/shop',
            'https://a-token@bitbucket.org/acme/shop'          => 'https://bitbucket.org/acme/shop',
            'https://a@b@github.com/acme/shop'                 => 'https://github.com/acme/shop',
            'git@github-work:acme/shop.git'                    => null,   // a name from ~/.ssh/config
            'https://git.acme.test/acme/shop.git'              => null,
            '/srv/git/shop.git'                                => null,
            'https://github.com/acme/../../shop'               => null,
        ] as $remote => $page) {
            file_put_contents("{$this->folder}/app/.git/config", "[core]\n\tbare = false\n[remote \"other\"]\n\turl = git@github.com:else/where.git\n[remote \"origin\"]\n\turl = {$remote}\n\tfetch = +refs/heads/*:refs/remotes/origin/*\n");
            self::assertSame($page, Repository::of("{$this->folder}/app"), $remote);
        }
        config(['lens.inbox' => "{$this->folder}/lens/inbox", 'lens.repository' => 'git@github.com:acme/shop.git']);
        self::assertStringContainsString('LENS_REPOSITORY is', (string) Lensd::current()->problem());
    }

    public function test_the_path_that_a_deploy_does_not_change(): void
    {
        mkdir("{$this->folder}/releases/12", recursive: true);
        self::assertNull(Starter::stablePath("{$this->folder}/releases/12"));
        symlink('releases/12', "{$this->folder}/current");
        self::assertSame("{$this->folder}/current", Starter::stablePath("{$this->folder}/releases/12"));
        self::assertSame("{$this->folder}/releases", Starter::stablePath("{$this->folder}/releases"));
        $name = 'lens-' . basename($this->folder);
        self::assertStringContainsString("/etc/systemd/system/{$name}.service", (new Starter("{$this->folder}/current", 'deploy'))->text('systemd'));
        self::assertStringContainsString('directory=/a%%b', (new Starter('/a%b', 'deploy'))->text('supervisor'));
    }

    public function test_who_can_write_to_the_inbox(): void
    {
        $inbox = "{$this->folder}/lens/inbox";
        mkdir($inbox, recursive: true);
        chmod($this->folder, 0755);
        [$me, $group, $other] = [fileowner($inbox), filegroup($inbox), ['user' => 54321, 'groups' => [54321]]];
        $member = ['user' => 54321, 'groups' => [54321, $group]];
        foreach ([[0700, 0700, "{$this->folder}/lens"], [0710, 0700, $inbox], [0710, 0770, null]] as [$lens, $mode, $blocked]) {
            chmod("{$this->folder}/lens", $lens);
            chmod($inbox, $mode);
            clearstatcache();
            self::assertNull(WebServer::blockedAt($inbox, ['user' => $me, 'groups' => []], toWrite: true));
            self::assertSame($blocked, WebServer::blockedAt($inbox, $member, toWrite: true));
            self::assertSame("{$this->folder}/lens", WebServer::blockedAt($inbox, $other, toWrite: true));
        }
    }

    public function test_lensd_must_read_what_the_web_server_writes(): void
    {
        $inbox = "{$this->folder}/lens/inbox";
        mkdir($inbox, recursive: true);
        $group  = filegroup($inbox);
        $me     = ['user' => fileowner($inbox), 'groups' => [54320]];
        $member = ['user' => 54321, 'groups' => [54321, $group]];
        foreach ([[0770, $me, $me, true], [0770, $member, $me, false], [0770, $member, ['groups' => [$group]] + $me, true],
            [0777, ['groups' => [54321]] + $member, ['groups' => [$group]] + $me, false], [0750, $member, ['groups' => [$group]] + $me, false]] as [$mode, $writer, $reader, $isRead]) {
            chmod($inbox, $mode);
            clearstatcache();
            self::assertSame($isRead, WebServer::isReadBy($inbox, $writer, $reader));
        }
    }

    public function test_nobody_else_can_replace_the_program_and_git_does_not_see_it(): void
    {
        $this->app->useStoragePath($this->folder);
        mkdir("{$this->folder}/lens");
        chmod("{$this->folder}/lens", 0777);
        $this->installs("{$this->folder}/right")->assertSuccessful()->run();
        clearstatcache();
        self::assertSame(0755, fileperms("{$this->folder}/lens") & 0777);
        self::assertSame("*\n", file_get_contents("{$this->folder}/lens/.gitignore"));
    }

    private function installs(string $from)
    {
        return $this->artisan('lens:install', ['--from' => $from, '--no-interaction' => true]);
    }

    private function useProgram(string $program): void
    {
        $sum = hash('sha256', $program);
        file_put_contents("{$this->folder}/sums", "{$sum}  lensd-9.9.9-linux-amd64\n{$sum}  lensd-9.9.9-linux-arm64\n");
        $this->app->bind(InstallCommand::class, fn (): InstallCommand => new InstallCommand("{$this->folder}/sums"));
    }

    /** @return list<string> */
    private function files(): array
    {
        return array_values(array_diff(scandir("{$this->folder}/lens"), ['.', '..']));
    }

    private function serve(): string
    {
        $free = stream_socket_server('tcp://127.0.0.1:0');
        $at   = stream_socket_get_name($free, false);
        fclose($free);
        $this->server = proc_open([PHP_BINARY, '-S', $at, __DIR__ . '/downloads.php'], [2 => ['file', '/dev/null', 'w']], $pipes, null, ['PROGRAM' => "{$this->folder}/right"]);
        for ($try = 0; ($open = @stream_socket_client("tcp://{$at}")) === false && $try < 100; $try++) {
            usleep(50_000);
        }
        self::assertNotFalse($open);

        return "http://{$at}";
    }
}
