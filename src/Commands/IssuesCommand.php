<?php

namespace DevSarto\TelescopeLens\Commands;

use DevSarto\TelescopeLens\Services\Issues\IssueRecorder;
use DevSarto\TelescopeLens\Services\Issues\IssueRepository;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class IssuesCommand extends Command
{
    protected $signature = 'telescope-lens:issues
                            {--status=unresolved : unresolved, resolved, ignored or all}
                            {--sort=last_seen    : last_seen, first_seen, occurrences or users}
                            {--search=           : Filter by exception, message, route or file}
                            {--limit=20          : How many issues to show}
                            {--resolve=*         : Mark these issue ids as resolved}
                            {--ignore=*          : Mark these issue ids as ignored}
                            {--reopen=*          : Mark these issue ids as unresolved}
                            {--json              : Output JSON}';

    protected $description = 'List the exceptions Telescope Lens has grouped into issues, or change their status.';

    public function handle(IssueRepository $issues): int
    {
        $changes = [
            IssueRecorder::STATUS_RESOLVED   => (array) $this->option('resolve'),
            IssueRecorder::STATUS_IGNORED    => (array) $this->option('ignore'),
            IssueRecorder::STATUS_UNRESOLVED => (array) $this->option('reopen'),
        ];

        $changed = false;
        foreach ($changes as $status => $ids) {
            foreach ($ids as $id) {
                $changed = true;
                $issue   = ctype_digit((string) $id) ? $issues->setStatus((int) $id, $status, 'cli') : null;

                $issue
                    ? $this->components->info("#{$id} is now {$status}.")
                    : $this->components->error("Issue #{$id} not found.");
            }
        }

        if ($changed) {
            return self::SUCCESS;
        }

        $status = (string) $this->option('status');
        if (! in_array($status, [...IssueRecorder::STATUSES, 'all'], true)) {
            $this->components->error('Unknown status. Use unresolved, resolved, ignored or all.');

            return self::FAILURE;
        }

        try {
            $result = $issues->list([
                'status'   => $status,
                'sort'     => (string) $this->option('sort'),
                'q'        => (string) $this->option('search'),
                'per_page' => max(1, min(100, (int) $this->option('limit'))),
            ]);
        } catch (\Throwable $e) {
            $this->components->error('Could not read issues: ' . $e->getMessage());
            $this->line('  If the tables are missing, run <fg=cyan>php artisan migrate</>.');

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $counts = $result['counts'];
        $this->newLine();
        $this->line(sprintf(
            '  <options=bold>%d</> unresolved · %d resolved · %d ignored',
            $counts['unresolved'] ?? 0, $counts['resolved'] ?? 0, $counts['ignored'] ?? 0
        ));
        $this->newLine();

        if ($result['issues'] === []) {
            $this->components->info($status === 'unresolved' ? 'No open issues.' : 'No issues match.');

            return self::SUCCESS;
        }

        $this->table(
            ['#', 'Exception', 'Message', 'Where', 'Events', 'Users', 'Last seen'],
            array_map(fn (array $issue) => [
                $issue['id'],
                $issue['short_class'] . ($issue['is_regression'] ? ' <fg=red>(regression)</>' : ($issue['is_new'] ? ' <fg=cyan>(new)</>' : '')),
                Str::limit((string) $issue['message'], 50),
                Str::limit((string) ($issue['culprit'] ?: $issue['file']), 36),
                number_format($issue['occurrences']),
                number_format($issue['users_affected']),
                $issue['last_seen_at'] ? \Carbon\Carbon::parse($issue['last_seen_at'])->diffForHumans(null, true, true) : '—',
            ], $result['issues'])
        );

        if ($result['has_more']) {
            $this->line("  Showing {$this->option('limit')} of {$result['total']}. Use <fg=cyan>--limit</> to see more.");
        }

        return self::SUCCESS;
    }
}
