<?php

namespace DevSarto\TelescopeLens\Services\Tracing;

use DevSarto\TelescopeLens\Dtos\BatchContext;
use DevSarto\TelescopeLens\Dtos\JobRun;
use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;
use Illuminate\Database\Query\Builder;

/**
 * Connects a queued job's Telescope entries across workers.
 *
 * A job's entry is stored in the batch that queued it; each attempt is stored in the worker's
 * own batch, which JobTracer tags `lens:job:<uuid>:<attempt>` (JobTag). A job queued during
 * another job's run is stored in that run's batch. So from any run, the tag names its job and
 * attempt, the job's batch is where it was queued, and if that batch is itself a job's run,
 * the walk goes on up to the request, command or schedule that started it all. Every step is
 * an indexed lookup: by batch_id, by uuid, or by tag.
 *
 * Entries stored before the tag existed are found the old way: the job in the queuing batch
 * whose `updated_batch_id` names the run, read only when that batch is known.
 */
final class JobCorrelation
{
    use UsesTelescopeDatabase;

    /** Jobs queued by jobs, followed up at most this far. */
    public const MAX_DEPTH = 10;

    private const PRIMARY_TYPES = ['request', 'job', 'command', 'schedule', 'exception'];

    /** The batch's context: a job's run when its tag (or the queuing batch given) says so. */
    public function forBatch(string $batchId, ?string $dispatchBatchId = null): BatchContext
    {
        if ($dispatchBatchId !== null && $dispatchBatchId !== '') {
            return BatchContext::fromIds($dispatchBatchId, $batchId);
        }

        $run = $this->runIn($batchId);

        return $run !== null && is_string($run->job->batch_id) && $run->job->batch_id !== ''
            ? BatchContext::fromIds($run->job->batch_id, $batchId)
            : BatchContext::fromIds($batchId);
    }

    /** The context of a job's latest finished run, by the job entry's uuid; null when there is no such job. */
    public function forJob(string $jobUuid): ?BatchContext
    {
        $job = $this->job($jobUuid);

        return $job !== null && $job->batch_id ? BatchContext::fromEntry($job) : null;
    }

    /** The job, and the attempt, whose run this batch is; null when the batch is no job's run. */
    public function runIn(string $batchId, ?string $dispatchBatchId = null): ?JobRun
    {
        $tag = $this->tags()
            ->where('telescope_entries.batch_id', $batchId)
            ->where('telescope_entries_tags.tag', 'like', JobTag::PREFIX . '%')
            ->value('telescope_entries_tags.tag');

        [$uuid, $attempt] = (is_string($tag) ? JobTag::parse($tag) : null) ?? [null, null];
        if ($uuid !== null) {
            $job = $this->job($uuid);

            return $job !== null ? new JobRun($job, $attempt) : null;
        }

        // Stored before the tag: one batch's job entries, read only when that batch is known.
        if ($dispatchBatchId === null || $dispatchBatchId === '') {
            return null;
        }

        $job = $this->telescopeQuery()
            ->where('batch_id', $dispatchBatchId)
            ->where('type', 'job')
            ->get()
            ->first(fn ($job) => (json_decode((string) $job->content, true)['updated_batch_id'] ?? null) === $batchId);

        return $job !== null ? new JobRun($job, null) : null;
    }

    /**
     * Where each attempt of a job ran, by its tags.
     *
     * @return array<int, string>  attempt → batch_id
     */
    public function runsOf(string $jobUuid): array
    {
        $runs = [];
        foreach ($this->tags()
            ->where('telescope_entries_tags.tag', 'like', JobTag::prefixFor($jobUuid) . '%')
            ->get(['telescope_entries_tags.tag', 'telescope_entries.batch_id']) as $row) {
            [$uuid, $attempt] = JobTag::parse((string) $row->tag) ?? [null, null];
            if ($uuid === $jobUuid) {
                $runs[$attempt] = $row->batch_id;
            }
        }
        ksort($runs);

        return $runs;
    }

    /**
     * What started a job's run: the request, command or schedule at the top, and the jobs in
     * between, nearest first. Without the tags, the top is the queuing batch, as before.
     *
     * @return array{0: object|null, 1: list<object>}  [trigger entry, parent job entries]
     */
    public function origin(BatchContext $context): array
    {
        $parents = [];
        $batchId = $context->dispatchBatchId;
        $seen    = [$context->workBatchId() => true];

        while (count($parents) < self::MAX_DEPTH && ! isset($seen[$batchId])) {
            $seen[$batchId] = true;
            $parent = $this->runIn($batchId)?->job;
            if ($parent === null || ! is_string($parent->batch_id) || $parent->batch_id === '') {
                break;
            }
            $parents[] = $parent;
            $batchId   = $parent->batch_id;
        }

        $trigger = $this->telescopeQuery()
            ->where('batch_id', $batchId)
            ->whereIn('type', self::PRIMARY_TYPES)
            ->orderByDesc('sequence')
            ->first();

        return [$trigger, $parents];
    }

    private function job(string $uuid): ?object
    {
        return $this->telescopeQuery()->where('uuid', $uuid)->where('type', 'job')->first();
    }

    /** Tags with the entry they are on: the tag index, then the entry by uuid. */
    private function tags(): Builder
    {
        return $this->telescopeQuery('telescope_entries_tags')
            ->join('telescope_entries', 'telescope_entries.uuid', '=', 'telescope_entries_tags.entry_uuid');
    }
}
