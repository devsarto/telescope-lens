<?php

namespace DevSarto\TelescopeLens\Commands;

use DevSarto\TelescopeLens\Services\Issues\BackfillRun;
use DevSarto\TelescopeLens\Services\Issues\IssueRecorder;
use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;
use Illuminate\Console\Command;

class IssuesBackfillCommand extends Command
{
    use UsesTelescopeDatabase;

    protected $signature = 'telescope-lens:issues:backfill
                            {--hours=  : Only exceptions recorded in the last N hours (default: everything Telescope still holds)}
                            {--chunk=200 : Exceptions per database round trip}';

    protected $description = 'Group exceptions already stored by Telescope into issues. Safe to run more than once; sends no alerts.';

    public function handle(IssueRecorder $recorder): int
    {
        if (! config('telescope-lens.issues.enabled', true)) {
            $this->components->error('Issue tracking is disabled (TELESCOPE_LENS_ISSUES=false).');

            return self::FAILURE;
        }

        $query = $this->telescopeQuery()->where('type', 'exception');

        if (($hours = $this->option('hours')) !== null && $hours !== '') {
            $query->where('created_at', '>=', now()->subHours(max(1, (int) $hours))->toDateTimeString());
        }

        $total = (clone $query)->count();
        if ($total === 0) {
            $this->components->info('Telescope holds no exception entries to backfill.');

            return self::SUCCESS;
        }

        $recorded = 0;
        $run      = new BackfillRun();   // one pass: what each issue held before it started
        $bar      = $this->output->createProgressBar($total);
        $bar->start();

        // Oldest first, so first_seen / last_seen and the "latest occurrence" sample end up right.
        $query->orderBy('sequence')->chunk(max(10, (int) $this->option('chunk')), function ($exceptions) use ($recorder, $run, &$recorded, $bar) {
            // Sibling request / job / command entries supply "where it happened" and the user.
            $batchIds = $exceptions->pluck('batch_id')->filter()->unique()->values();
            $siblings = $batchIds->isEmpty()
                ? collect()
                : $this->telescopeQuery()
                    ->whereIn('batch_id', $batchIds->all())
                    ->whereIn('type', ['request', 'job', 'command', 'schedule'])
                    ->get()
                    ->groupBy('batch_id');

            foreach ($exceptions as $exception) {
                $batch     = $exception->batch_id ? ($siblings[$exception->batch_id] ?? collect())->all() : [];
                $recorded += $recorder->record([$exception, ...$batch], alert: false, backfill: $run);
                $bar->advance();
            }
        });

        $bar->finish();
        $this->newLine(2);

        $this->components->info("Recorded {$recorded} of {$total} exception(s). The rest were already counted or are ignored by config.");

        return self::SUCCESS;
    }
}
