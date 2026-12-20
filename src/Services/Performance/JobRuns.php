<?php

namespace DevSarto\TelescopeLens\Services\Performance;

use DevSarto\TelescopeLens\Services\BatchViewService;
use DevSarto\TelescopeLens\Services\Tracing\JobCorrelation;
use DevSarto\TelescopeLens\Services\Tracing\JobTag;
use DevSarto\TelescopeLens\Support\JobContent;
use DevSarto\TelescopeLens\Support\Timestamp;
use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;

/**
 * The runs behind a job's numbers on the Jobs page: each attempt of the latest jobs of that
 * class Telescope still holds, newest first, each one a link to its own timeline in Explore.
 *
 * Jobs are found by their class tag (JobTag::forClass), and each attempt's batch by its run
 * tag: indexed lookups, a handful of queries whatever the number of jobs. A run that threw
 * carries the issue its exception was grouped into. Jobs queued before the tag existed are not
 * listed; their runs are still in Explore.
 */
class JobRuns
{
    use UsesTelescopeDatabase;

    public function __construct(
        private readonly JobCorrelation   $correlation,
        private readonly BatchViewService $batches,
    ) {}

    /**
     * @return array{runs: list<array<string, mixed>>, jobs: int}
     */
    public function find(string $name, int $hours, int $limit = 30, ?string $connection = null, ?string $queue = null): array
    {
        $limit    = max(1, min($limit, 100));
        $narrowed = $connection !== null || $queue !== null;
        $jobs     = $this->telescopeQuery()
            ->where('type', 'job')
            ->where('created_at', '>=', now()->subHours(max(1, $hours))->toDateTimeString())
            ->whereIn('uuid', $this->telescopeQuery('telescope_entries_tags')
                ->where('tag', JobTag::forClass($name))
                ->select('entry_uuid'))
            ->orderByDesc('sequence')
            // One class on several queues: its jobs are told apart by their content, so read more.
            ->limit($narrowed ? 100 : $limit)
            ->get()
            ->each(fn ($job) => $job->decoded = json_decode((string) $job->content, true) ?: [])
            ->filter(fn ($job) => ($connection === null || ($job->decoded['connection'] ?? null) === $connection)
                && ($queue === null || ($job->decoded['queue'] ?? 'default') === $queue))
            ->take($limit)
            ->values();

        $attempts = [];
        foreach ($jobs as $job) {
            $attempts[$job->uuid] = JobContent::attempts($job->decoded);
        }
        $batches = $this->correlation->runsOfMany(array_map(fn (array $list) => count($list) ?: 1, $attempts));

        $runs = [];
        foreach ($jobs as $job) {
            foreach ($attempts[$job->uuid] as $attempt) {
                $n = (int) $attempt['attempt'];
                $runs[] = [
                    'job_uuid'    => $job->uuid,
                    'attempt'     => $n,
                    'outcome'     => $attempt['outcome'] ?? null,
                    'started_at'  => isset($attempt['started_at']) ? Timestamp::iso($attempt['started_at']) : null,
                    'duration_ms' => $attempt['duration_ms'] ?? null,
                    'wait_ms'     => $attempt['wait_ms'] ?? null,
                    'exception'   => $attempt['exception'] ?? null,
                    'message'     => ($attempt['outcome'] ?? null) === 'failed' ? JobContent::failureMessage($job->decoded) : null,
                    // The row Explore opens: the job, on this attempt's batch; a sync job ran in its caller's.
                    'entry'       => match (true) {
                        isset($batches[$job->uuid][$n])                                => $this->batches->runRow($job, $batches[$job->uuid][$n], $n),
                        ($job->decoded['connection'] ?? null) === 'sync' && $job->batch_id => $this->batches->runRow($job, $job->batch_id, $n),
                        default                                                       => null,
                    },
                ];
            }
        }
        usort($runs, fn ($a, $b) => strcmp((string) $b['started_at'], (string) $a['started_at']));
        $runs   = array_slice($runs, 0, $limit);
        $issues = $this->issuesOf(array_values(array_filter(array_map(
            fn ($r) => in_array($r['outcome'], ['failed', 'released', 'timed_out'], true) ? ($r['entry']['run_batch_id'] ?? null) : null,
            $runs,
        ))));
        foreach ($runs as &$run) {
            $run['issue'] = $issues[$run['entry']['run_batch_id'] ?? ''] ?? null;
        }

        return ['runs' => $runs, 'jobs' => $jobs->count()];
    }

    /**
     * The issue each batch's exception was grouped into: its exceptions by the indexed batch
     * column, then their issue events by the indexed entry column.
     *
     * @param  list<string>  $batchIds
     * @return array<string, array{id: int, status: string, first_seen_at: ?string, regressed_at: ?string}>
     */
    private function issuesOf(array $batchIds): array
    {
        if ($batchIds === []) {
            return [];
        }

        try {
            $exceptions = $this->telescopeQuery()->whereIn('batch_id', array_unique($batchIds))->where('type', 'exception')
                ->pluck('batch_id', 'uuid');
            if ($exceptions->isEmpty()) {
                return [];
            }
            $events = $this->telescopeQuery('telescope_lens_issue_events')->whereIn('entry_uuid', $exceptions->keys()->all())
                ->pluck('issue_id', 'entry_uuid');
            $rows = $this->telescopeQuery('telescope_lens_issues')->whereIn('id', $events->unique()->values()->all())
                ->get(['id', 'status', 'first_seen_at', 'regressed_at'])->keyBy('id');
        } catch (\Throwable) {
            return [];   // issues not migrated
        }

        $iso = fn ($v) => $v ? \Carbon\Carbon::parse($v, config('app.timezone'))->toIso8601String() : null;
        $out = [];
        foreach ($events as $uuid => $issueId) {
            if (isset($rows[$issueId])) {
                $out[$exceptions[$uuid]] ??= [
                    'id'            => (int) $issueId,
                    'status'        => $rows[$issueId]->status,
                    'first_seen_at' => $iso($rows[$issueId]->first_seen_at),
                    'regressed_at'  => $iso($rows[$issueId]->regressed_at),
                ];
            }
        }

        return $out;
    }
}
