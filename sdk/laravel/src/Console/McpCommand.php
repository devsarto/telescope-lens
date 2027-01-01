<?php

namespace Lens\Laravel\Console;

use Illuminate\Console\Command;
use Lens\Laravel\Program\Lensd;
use Throwable;

/**
 * An AI assistant starts this and speaks with lensd over standard input and output. Nothing else may be written to standard
 * output, so what is wrong goes to standard error, which editors keep in the log of the MCP server.
 */
final class McpCommand extends Command
{
    use NamesUsers;

    protected $signature = 'lens:mcp
        {--allow-resolve : Let the assistant resolve issues and open them again}';

    protected $description = 'Answer an AI assistant in an editor about errors, slow requests and failed jobs (MCP)';

    public function handle(): int
    {
        try {
            $lensd   = Lensd::current();
            $problem = $this->problem($lensd);
            if ($problem === null) {
                return $lensd->answerAssistant((bool) $this->option('allow-resolve'));
            }
        } catch (Throwable $e) {
            $problem = $e->getMessage();
        }
        fwrite(STDERR, $problem . PHP_EOL);

        return self::FAILURE;
    }

    private function problem(Lensd $lensd): ?string
    {
        if (! is_executable($lensd->program())) {
            return "There is no program at {$lensd->program()} that this user can run. Run: php artisan lens:install. Or run this as the user that lensd runs as.";
        }
        if (! in_array($this->me(), [0, $lensd->owner()], true)) {
            $owner = $this->user($lensd->owner());

            return "Lens belongs to {$owner} here, and only that user can read its database. Use this command instead: sudo -n -u {$owner} php " . escapeshellarg(base_path('artisan')) . ' lens:mcp';
        }
        if (! function_exists('proc_open') && ! function_exists('pcntl_exec')) {
            return 'PHP cannot start programs here. Run: php artisan lens:install. It says what to change.';
        }

        return null;
    }
}
