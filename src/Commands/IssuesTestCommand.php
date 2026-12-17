<?php

namespace DevSarto\TelescopeLens\Commands;

use DevSarto\TelescopeLens\Services\Issues\FailingTestWriter;
use Illuminate\Console\Command;

class IssuesTestCommand extends Command
{
    protected $signature = 'telescope-lens:issues:test {id : The issue id}';

    protected $description = 'Print a Pest test that fails while an issue\'s bug is there, from what Telescope recorded';

    public function handle(FailingTestWriter $writer): int
    {
        $source = $writer->write((int) $this->argument('id'));

        if ($source === null) {
            $this->components->error("Issue #{$this->argument('id')} not found.");

            return self::FAILURE;
        }

        // Printed, never written into the application: the developer decides where it goes.
        $this->output->write($source);

        return self::SUCCESS;
    }
}
