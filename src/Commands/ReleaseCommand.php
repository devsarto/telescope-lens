<?php

namespace DevSarto\TelescopeLens\Commands;

use DevSarto\TelescopeLens\Services\Issues\ReleaseTracker;
use DevSarto\TelescopeLens\Services\ReleaseResolver;
use Illuminate\Console\Command;

class ReleaseCommand extends Command
{
    protected $signature = 'telescope-lens:release
        {version? : The release that was just deployed. Default: TELESCOPE_LENS_RELEASE, or the current git commit}
        {--environment= : Default: the current environment}';

    protected $description = 'Mark a release as deployed, so new issues and regressions can be read against it';

    public function handle(ReleaseTracker $tracker, ReleaseResolver $resolver): int
    {
        $version = (string) ($this->argument('version') ?: $resolver->current());

        if ($version === '') {
            $this->error('No version given, and none could be read from TELESCOPE_LENS_RELEASE or git.');

            return self::FAILURE;
        }

        $tracker->deployed($version, $this->option('environment') ?: null);
        $this->line("Release {$version} marked as deployed.");

        return self::SUCCESS;
    }
}
