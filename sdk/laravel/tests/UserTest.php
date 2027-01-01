<?php

namespace Lens\Laravel\Tests;

use Lens\Laravel\Program\Lensd;
use PHPUnit\Framework\Attributes\DataProvider;

/** With a small script in the place of lensd. The real one is given a password in real-app/install.sh. */
final class UserTest extends TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = $this->inbox;   // deleted after the test
        mkdir("{$this->folder}/inbox", recursive: true);
        config(['lens.inbox' => "{$this->folder}/inbox"]);
    }

    public function test_lensd_is_told_whom_to_add_and_to_which_database(): void
    {
        $this->useProgram();
        $this->artisan('lens:user', ['email' => 'jane@example.com'])->assertSuccessful()->run();
        self::assertSame("user\n-db\n{$this->folder}/lens.sqlite\n--\njane@example.com\n", file_get_contents("{$this->folder}/asked"));
        self::assertSame(0600, fileperms("{$this->folder}/lens.sqlite") & 0777);

        file_put_contents("{$this->folder}/other.sqlite", 'data');
        config(['lens.database' => "{$this->folder}/other.sqlite"]);
        $this->artisan('lens:user', ['email' => '-h'])->assertSuccessful()->run();
        self::assertSame("user\n-db\n{$this->folder}/other.sqlite\n--\n-h\n", file_get_contents("{$this->folder}/asked"));
        self::assertSame('data', file_get_contents("{$this->folder}/other.sqlite"));
    }

    public function test_it_fails_when_lensd_does(): void
    {
        $this->useProgram(code: 1);
        $this->artisan('lens:user', ['email' => 'jane'])->assertFailed()->run();
    }

    public function test_without_a_program_or_with_an_older_one(): void
    {
        $this->artisan('lens:user', ['email' => 'jane@example.com'])->expectsOutputToContain('Run: php artisan lens:install')->assertFailed()->run();
        $this->useProgram(help: '-port int');
        $this->artisan('lens:user', ['email' => 'jane@example.com'])->expectsOutputToContain('is an older one')->assertFailed()->run();
        self::assertSame(['inbox', 'lensd'], array_values(array_diff(scandir($this->folder), ['.', '..'])));
    }

    public function test_the_owner_of_the_database_has_to_run_it(): void
    {
        $this->useProgram();
        if (fileowner('/etc/passwd') === fileowner($this->folder)) {
            self::markTestSkipped('This is root.');
        }
        config(['lens.database' => '/etc/passwd']);
        $this->artisan('lens:user', ['email' => 'jane@example.com'])
            ->expectsOutputToContain('Lens belongs to root here')
            ->expectsOutputToContain("sudo -u root php artisan lens:user 'jane@example.com'")
            ->assertFailed()->run();
        self::assertFileDoesNotExist("{$this->folder}/asked");
    }

    /** @return iterable<array{mixed, ?string, list<string>}> the setting, where the dashboard is then, what lensd gets */
    public static function addresses(): iterable
    {
        yield [null, 'http://127.0.0.1:4880', []];
        yield ['', 'http://127.0.0.1:4880', []];
        yield ['off', null, ['-web-address=']];
        yield ['127.0.0.1:4881', 'http://127.0.0.1:4881', ['-web-address=127.0.0.1:4881']];
        yield [':4881', 'http://127.0.0.1:4881', ['-web-address=:4881']];
        yield ['0.0.0.0:4881', 'http://127.0.0.1:4881', ['-web-address=0.0.0.0:4881']];
        yield ['[::1]:4881', 'http://[::1]:4881', ['-web-address=[::1]:4881']];
    }

    /** @param list<string> $words */
    #[DataProvider('addresses')]
    public function test_where_the_dashboard_is(mixed $setting, ?string $address, array $words): void
    {
        $lensd = new Lensd(['inbox' => "{$this->folder}/inbox", 'web_address' => $setting]);
        self::assertNull($lensd->problem());
        self::assertSame($address, $lensd->dashboard());
        self::assertSame($words, array_slice($lensd->command(), 5));
    }

    public function test_an_address_that_cannot_work_is_told(): void
    {
        foreach (['4881', 'http://127.0.0.1:4881', '127.0.0.1'] as $wrong) {
            self::assertStringContainsString('LENS_WEB_ADDRESS', (string) (new Lensd(['inbox' => "{$this->folder}/inbox", 'web_address' => $wrong]))->problem());
        }
    }

    private function useProgram(string $help = '-web-address string', int $code = 0): void
    {
        file_put_contents("{$this->folder}/lensd", <<<SH
            #!/bin/sh
            if test "$1" = -h; then echo '  {$help}' >&2; exit 0; fi
            printf '%s\\n' "$@" > '{$this->folder}/asked'
            exit {$code}

            SH);
        chmod("{$this->folder}/lensd", 0755);
    }
}
