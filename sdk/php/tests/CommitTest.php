<?php

namespace Lens\Tests;

use ErrorException;
use Lens\Commit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CommitTest extends TestCase
{
    private const A = '3f2a91c0b7de4856a1c09e7f5b3d2468ace01357';
    private const B = 'ffffffffffffffffffffffffffffffffffffffff';

    private string $folder;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/lens-commit-' . bin2hex(random_bytes(6));
        mkdir($this->folder);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->folder));
    }

    /** What Git itself makes, and what Git itself says. */
    public function test_every_way_git_keeps_it(): void
    {
        foreach (['sha1' => 40, 'sha256' => 64] as $format => $length) {
            $app = "{$this->folder}/{$format}";
            $this->git($this->folder, "init -q -b feature/one --object-format={$format} {$app}");
            self::assertNull(Commit::of($app), 'There is no commit yet.');
            $first = $this->commit($app);
            self::assertSame([$first, $length], [Commit::of($app), strlen($first)]);

            // In packed-refs, and then in its own file again, which counts.
            $this->git($app, 'branch feature/one-more && git tag feature/one && git pack-refs --all');
            self::assertFileDoesNotExist("{$app}/.git/refs/heads/feature/one");
            self::assertSame($first, Commit::of($app));
            $second = $this->commit($app);
            self::assertSame($second, Commit::of($app));

            $this->git($app, "worktree add -q -b other {$app}-worktree {$first}");
            self::assertSame($first, Commit::of("{$app}-worktree"));
            $third = $this->commit("{$app}-worktree");
            $this->git($app, 'pack-refs --all');
            self::assertSame([$third, $second], [Commit::of("{$app}-worktree"), Commit::of($app)]);

            $this->git($app, "checkout -q {$first}");   // no branch
            self::assertSame($first, Commit::of($app));
        }
        $this->git("{$this->folder}/sha1", "-c protocol.file.allow=always submodule --quiet add {$this->folder}/sha1-worktree inner");
        self::assertStringStartsWith('gitdir: ../', file_get_contents("{$this->folder}/sha1/inner/.git"));
        self::assertSame($this->git("{$this->folder}/sha1/inner", 'rev-parse HEAD'), Commit::of("{$this->folder}/sha1/inner"));
    }

    public function test_the_file_of_capistrano_and_deployer(): void
    {
        file_put_contents("{$this->folder}/REVISION", self::A . "\n");
        self::assertSame(self::A, Commit::of($this->folder));
        $this->write(['HEAD' => self::B]);
        self::assertSame(self::B, Commit::of($this->folder));
        file_put_contents("{$this->folder}/REVISION", "1234\n");
        $this->write(['HEAD' => '']);
        self::assertNull(Commit::of($this->folder));
    }

    /** With umask 027 a branch file can be closed to the web server, and packed-refs, from before, open. */
    public function test_an_older_commit_is_never_taken_for_one_that_cannot_be_read(): void
    {
        $this->needsRights();
        $this->write(['HEAD' => 'ref: refs/heads/feature/one', 'refs/heads/feature/one' => self::B, 'packed-refs' => self::A . " refs/heads/feature/one\n"]);
        self::assertSame(self::B, Commit::of($this->folder));
        $git = "{$this->folder}/.git";
        foreach (['refs/heads/feature/one', 'refs/heads/feature', 'refs/heads', 'refs'] as $closed) {
            $rights = fileperms("{$git}/{$closed}");
            chmod("{$git}/{$closed}", 0);
            clearstatcache();
            self::assertNull(Commit::of($this->folder), $closed);
            chmod("{$git}/{$closed}", $rights);
        }
        unlink("{$git}/refs/heads/feature/one");
        self::assertSame(self::A, Commit::of($this->folder));
        rmdir("{$git}/refs/heads/feature");   // Git does that too
        self::assertSame(self::A, Commit::of($this->folder));
    }

    public function test_revision_counts_only_when_git_has_nothing_to_say(): void
    {
        $git = "{$this->folder}/.git";
        file_put_contents("{$this->folder}/REVISION", self::A);
        foreach (["gitdir: /not/there\n", "gitdir: ../not/there\n"] as $nowhere) {
            file_put_contents($git, $nowhere);
            self::assertSame(self::A, Commit::of($this->folder), $nowhere);
        }
        unlink($git);
        $this->write(['HEAD' => 'ref: refs/heads/.invalid', 'reftable/tables.list' => 'x']);
        self::assertSame(self::A, Commit::of($this->folder), 'The new storage.');
        $this->write(['HEAD' => 'ref: refs/heads/main']);
        self::assertNull(Commit::of($this->folder), 'A branch that is not there.');

        $this->needsRights();
        $this->write(['HEAD' => self::B]);
        mkdir("{$this->folder}/worktree");
        file_put_contents("{$this->folder}/worktree/.git", 'gitdir: ../.git/inner');
        file_put_contents("{$this->folder}/worktree/REVISION", self::A);
        foreach (["{$git}/HEAD", $git] as $closed) {
            $rights = fileperms($closed);
            chmod($closed, 0);
            clearstatcache();
            self::assertNull(Commit::of($this->folder), $closed);
            self::assertSame($closed === $git ? null : self::A, Commit::of("{$this->folder}/worktree"), $closed);
            chmod($closed, $rights);
        }
        chmod("{$this->folder}/worktree/.git", 0);
        self::assertNull(Commit::of("{$this->folder}/worktree"));
    }

    private function needsRights(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('Root can read everything.');
        }
    }

    /** One process with opcache is as PHP-FPM between two reloads: it runs what was there when it started. */
    public function test_a_deploy_into_the_folder_of_code_that_is_kept_in_memory(): void
    {
        if (! extension_loaded('Zend OPcache')) {
            self::markTestSkipped('Needs opcache.');
        }
        $app = "{$this->folder}/app";
        $this->git($this->folder, "init -q -b main {$app}");
        putenv('GIT_COMMITTER_DATE=' . (time() - 3600) . ' +0000');   // an hour ago
        $first = $this->commit($app);
        putenv('GIT_COMMITTER_DATE');
        touch("{$app}/.git/logs/HEAD", time() - 3600);
        $deploy = 'git remote add origin /x && git -c user.name=x -c user.email=x@example.com commit -q --allow-empty -m second';   // the first also changes .git/config
        $tell   = '$tell = static fn () => print((Lens\Commit::of($argv[1]) ?? "none") . "\n"); $tell();'
            . 'chdir($argv[1]); exec($argv[2]); touch(".git/logs/HEAD", time() + 5); clearstatcache(); $tell();';
        $run = function (string $settings, string $code) use ($app, $deploy): array {
            exec(PHP_BINARY . " -d opcache.enable=1 {$settings} -d display_errors=1 -r " . escapeshellarg('require "' . dirname(__DIR__) . '/src/Commit.php"; set_error_handler(static function ($level, $text) { echo (error_reporting() & $level) === 0 ? "" : $text; }); ' . $code)
                . ' ' . escapeshellarg($app) . ' ' . escapeshellarg($deploy) . ' 2>&1', $output);

            return $output;
        };
        $kept = '-d opcache.enable_cli=1 -d opcache.validate_timestamps=0';
        self::assertSame([$first, 'none'], $run($kept, $tell));
        $second = $this->git($app, 'rev-parse HEAD');
        touch("{$app}/.git/logs/HEAD", time() - 5);
        self::assertSame([$second], $run($kept, '$tell = print((Lens\Commit::of($argv[1]) ?? "none"));'), 'After the reload.');

        // A new folder for each release: its code was never in memory.
        putenv('GIT_COMMITTER_DATE=' . (time() + 5) . ' +0000');
        $this->git($this->folder, "clone -q {$app} new");
        putenv('GIT_COMMITTER_DATE');
        touch("{$this->folder}/new/.git/logs/HEAD", time() + 6);
        $new = 'print(Lens\Commit::of($argv[1] . "/../new") ?? "none");';
        self::assertSame([$second], $run($kept, $new));

        // It looks at the files, or keeps nothing.
        touch("{$app}/.git/logs/HEAD", time() + 60);
        $now = 'print(Lens\Commit::of($argv[1]) ?? "none");';
        self::assertSame(['none'], $run($kept, $now));
        foreach (['-d opcache.enable_cli=1 -d opcache.validate_timestamps=1', '-d opcache.enable_cli=0 -d opcache.validate_timestamps=0',
            '-d opcache.enable_cli=0 -d opcache.validate_timestamps=0 -d opcache.restrict_api=/not/here'] as $settings) {
            self::assertSame([$second], $run($settings, $now), $settings);
        }
        // Nobody can say whether the code is older: nothing, and no warning.
        foreach (['-d opcache.restrict_api=/not/here', '-d disable_functions=opcache_get_status'] as $closed) {
            self::assertSame(['none'], $run("{$kept} {$closed}", $now), $closed);
        }
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function strange(): iterable
    {
        yield 'nothing'            => [[]];
        yield 'empty'              => [['HEAD' => '']];
        yield 'short'              => [['HEAD' => substr(self::A, 0, 12)]];
        yield 'no hash'            => [['HEAD' => str_repeat('g', 40)]];
        yield '41 characters'      => [['HEAD' => self::A . 'a']];
        yield 'binary'             => [['HEAD' => str_repeat("\0\xFF", 9000)]];
        yield 'no such branch'     => [['HEAD' => 'ref: refs/heads/main']];
        yield 'a folder'           => [['HEAD/x' => '', 'packed-refs/x' => '']];
        yield 'a branch of nobody' => [['HEAD' => 'ref: refs/heads/main', 'refs/heads/main' => 'x', 'packed-refs' => "# pack-refs\n\n" . self::A . " refs/heads/not-main\n" . self::A . ' refs/heads/main2']];
        yield 'the new storage'    => [['HEAD' => 'ref: refs/heads/.invalid', 'reftable/tables.list' => 'x']];
    }

    #[DataProvider('strange')]
    public function test_strange_contents(array $files): void
    {
        $this->write($files);
        set_error_handler(static fn (int $level, string $text) => throw new ErrorException($text));   // an application can have one that does not look at @
        try {
            self::assertNull(Commit::of($this->folder));
        } finally {
            restore_error_handler();
        }
    }

    public function test_a_git_file_that_leads_nowhere(): void
    {
        foreach (["gitdir: /not/there\n", "gitdir: \n", 'gitdir: .git', 'x', ''] as $text) {
            file_put_contents("{$this->folder}/.git", $text);
            self::assertNull(Commit::of($this->folder));
        }
    }

    public function test_files_that_cannot_be_read(): void
    {
        $this->write(['HEAD' => self::A]);
        $read = fn (string $settings): string => (string) shell_exec(PHP_BINARY . " {$settings} -d display_errors=1 -r " . escapeshellarg(
            'require "' . dirname(__DIR__) . '/src/Commit.php"; var_dump(Lens\Commit::of($argv[1]));'
        ) . ' ' . escapeshellarg($this->folder));
        self::assertStringContainsString(self::A, $read(''));
        self::assertSame("NULL\n", $read('-d open_basedir=' . escapeshellarg(dirname(__DIR__))));
        if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
            chmod("{$this->folder}/.git/HEAD", 0);
            self::assertSame("NULL\n", $read(''));
        }
    }

    private function write(array $files): void
    {
        foreach ($files as $name => $text) {
            @mkdir(dirname("{$this->folder}/.git/{$name}"), recursive: true);
            file_put_contents("{$this->folder}/.git/{$name}", $text);
        }
    }

    private function commit(string $folder): string
    {
        $this->git($folder, '-c user.name=x -c user.email=x@example.com -c commit.gpgsign=false commit -q --allow-empty -m ' . bin2hex(random_bytes(3)));

        return $this->git($folder, 'rev-parse HEAD');
    }

    private function git(string $folder, string $command): string
    {
        exec('cd ' . escapeshellarg($folder) . " && git {$command} 2>&1", $output, $code);
        self::assertSame(0, $code, implode("\n", $output));

        return implode("\n", $output);
    }
}
