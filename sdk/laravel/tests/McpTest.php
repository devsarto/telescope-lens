<?php

namespace Lens\Laravel\Tests;

/** With a small script in the place of lensd, and artisan as a program of its own: it becomes lensd. */
final class McpTest extends TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = $this->inbox;   // deleted after the test
        mkdir("{$this->folder}/inbox", recursive: true);
    }

    public function test_it_becomes_lensd_which_gets_what_the_assistant_writes(): void
    {
        $this->useProgram();
        self::assertSame([0, "mcp\n-db\n{$this->folder}/lens.sqlite\ngot a question\n", ''], $this->lensMcp("a question\n"));
        self::assertSame([0, "mcp\n-db\n{$this->folder}/lens.sqlite\n-allow-resolve\ngot a question\n", ''], $this->lensMcp("a question\n", '--allow-resolve'));
    }

    public function test_what_is_wrong_is_not_on_standard_output(): void
    {
        [$code, $output, $errors] = $this->lensMcp('');
        self::assertSame([1, ''], [$code, $output]);
        self::assertStringContainsString('Run: php artisan lens:install', $errors);
    }

    public function test_only_the_owner_of_the_database_can_read_it(): void
    {
        $this->useProgram();
        if (fileowner('/etc/passwd') === fileowner($this->folder)) {
            self::markTestSkipped('This is root.');
        }
        symlink('/etc/passwd', "{$this->folder}/lens.sqlite");
        [$code, $output, $errors] = $this->lensMcp('');
        self::assertSame([1, ''], [$code, $output]);
        self::assertStringContainsString('sudo -n -u root php', $errors);
    }

    /** @return array{int, string, string} the exit code, standard output and standard error */
    private function lensMcp(string $input, string ...$options): array
    {
        $process = proc_open([PHP_BINARY, __DIR__ . '/artisan.php', 'lens:mcp', ...$options], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, ['LENS_INBOX' => "{$this->folder}/inbox"] + getenv());
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);

        return [proc_close($process), $output, $errors];
    }

    private function useProgram(): void
    {
        file_put_contents("{$this->folder}/lensd", "#!/bin/sh\nprintf '%s\\n' \"\$@\"\nread -r line\necho \"got \$line\"\n");
        chmod("{$this->folder}/lensd", 0755);
    }
}
