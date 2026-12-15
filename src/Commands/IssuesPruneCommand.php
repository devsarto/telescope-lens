<?php

namespace DevSarto\TelescopeLens\Commands;

use DevSarto\TelescopeLens\Services\Issues\IssueRepository;
use Illuminate\Console\Command;

class IssuesPruneCommand extends Command
{
    protected $signature = 'telescope-lens:issues:prune
                            {--resolved-days= : Delete resolved / ignored issues not seen for this many days (default: config, 90)}
                            {--stats-days=    : Delete hourly trend rows older than this many days (default: config, 30)}';

    protected $description = 'Delete old resolved / ignored issues and old trend data. Unresolved issues are never deleted.';

    public function handle(IssueRepository $issues): int
    {
        $resolvedDays = (int) ($this->option('resolved-days') ?? config('telescope-lens.issues.retention.resolved_days', 90));
        $statsDays    = (int) ($this->option('stats-days') ?? config('telescope-lens.issues.retention.stats_days', 30));

        try {
            $deleted = $issues->prune($resolvedDays, $statsDays);
        } catch (\Throwable $e) {
            $this->components->error('Prune failed: ' . $e->getMessage());

            return self::FAILURE;
        }

        $this->components->info(sprintf(
            'Deleted %d issue(s) resolved or ignored for more than %d days, and %d trend row(s) older than %d days.',
            $deleted['issues'], $resolvedDays, $deleted['stats'], $statsDays
        ));

        return self::SUCCESS;
    }
}
