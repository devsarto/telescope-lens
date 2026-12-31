<?php

namespace DevSarto\TelescopeLens\Services;

use DateTime;
use DevSarto\TelescopeLens\Dtos\BatchContext;
use DevSarto\TelescopeLens\Dtos\JobRun;
use DevSarto\TelescopeLens\Enums\EntryType;
use DevSarto\TelescopeLens\Services\Performance\RouteTag;
use DevSarto\TelescopeLens\Services\Tracing\JobCorrelation;
use DevSarto\TelescopeLens\Services\Tracing\JobTag;
use DevSarto\TelescopeLens\Services\Tracing\SpanRecorder;
use DevSarto\TelescopeLens\Support\JobContent;
use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;

/**
 * Handles batch-view, batch-tree, and timeline (sequence) queries.
 *
 * Depends on FilterBuilder for applying filter clauses and EntryFormatterService
 * for output formatting. Uses the UsesTelescopeDatabase trait for connection management.
 */
class BatchViewService
{
    use UsesTelescopeDatabase;

    public function __construct(
        private EntryFormatterService $formatter,
        private FilterBuilder         $filterBuilder,
        private JobCorrelation        $correlation,
    ) {}

    /**
     * Fetch the most recent Telescope entries matching the given filters.
     */
    public function getRecentEntries(array $filters = [], int $limit = 50): array
    {
        $hasActiveFilter = !empty($filters['type'])
            || !empty($filters['tag'])
            || !empty($filters['user_id'])
            || !empty($filters['batch_id'])
            || !empty($filters['family_hash'])
            || !empty($filters['status'])
            || !empty($filters['method'])
            || !empty($filters['level'])
            || !empty($filters['date_range']);

        // One row per batch (Explore): which entries can stand for a batch is decided below, so
        // the index_only filter's own "on the index" condition must not drop a job's run.
        $batchRoots = !empty($filters['index_only']) && !$hasActiveFilter;
        $builder    = $this->filterBuilder->applyFiltersToBuilder(
            $this->telescopeQuery()->orderBy('sequence', 'desc'),
            $batchRoots ? array_diff_key($filters, ['index_only' => true]) : $filters,
        );

        if (!$hasActiveFilter) {
            $listed = fn ($q) => $q->where('should_display_on_index', 1)->whereNotIn('type', EntryType::hiddenValues());

            // One row per batch (Explore): a queued job's run counts by its tagged entry, which
            // may be of a hidden type (a query) or an exception Telescope took off the index
            // when it happened again; asJobRuns() shows it as the job that ran.
            if ($batchRoots) {
                $builder->where(fn ($q) => $q->where($listed)->orWhereExists($this->taggedAsJobRun()));
            } else {
                $builder->where($listed);
            }
        }

        return $builder->limit($limit)
            ->get()
            ->map(fn ($entry) => $this->formatter->formatEntry($entry))
            ->toArray();
    }

    /**
     * The search text IndexBatchJob composed for a batch. It is stored once, on the batch's
     * primary entry, so it has to be looked up rather than read off an arbitrary row.
     */
    public function batchSearchText(string $batchId): string
    {
        return trim((string) $this->telescopeQuery()
            ->where('batch_id', $batchId)
            ->whereNotNull('search_text')
            ->orderBy('sequence')
            ->value('search_text'));
    }

    /**
     * Return one representative entry per batch, ordered by most recent activity.
     *
     * @return array{0: array, 1: bool}  [formatted entries, hasMore]
     */
    public function getBatchViewRoots(array $filters, int $limit): array
    {
        $typePriority = ['request' => 1, 'job' => 2, 'command' => 3, 'schedule' => 4, 'exception' => 5];

        $batchBest  = [];
        $standalone = [];

        $baseFilters = $filters;
        unset($baseFilters['before_sequence']);
        $cursor    = $filters['before_sequence'] ?? null;

        $chunkSize = 100;
        $maxRows   = 2000;
        $scanned   = 0;
        $hasMore   = false;

        while ($scanned < $maxRows) {
            $iterFilters = array_merge($baseFilters, ['index_only' => true]);
            if ($cursor !== null) {
                $iterFilters['before_sequence'] = $cursor;
            }

            $chunk    = $this->getRecentEntries($iterFilters, $chunkSize);
            $scanned += count($chunk);

            foreach ($chunk as $entry) {
                $bid      = $entry['batch_id'] ?? null;
                $priority = $typePriority[$entry['type']] ?? 99;

                if ($bid === null) {
                    $standalone[] = $entry;
                } elseif (!isset($batchBest[$bid])) {
                    $batchBest[$bid] = $entry;
                } elseif ($priority < ($typePriority[$batchBest[$bid]['type']] ?? 99)) {
                    $batchBest[$bid] = $entry;
                }
            }

            $totalUnique = count($standalone) + count($batchBest);

            if ($totalUnique > $limit) {
                $hasMore = true;
                break;
            }

            if (count($chunk) < $chunkSize) {
                break;
            }

            $last   = end($chunk);
            $cursor = $last['sequence'] ?? null;
            if ($cursor === null) break;
        }

        $result = array_merge($standalone, array_values($batchBest));
        usort($result, fn ($a, $b) => ($b['sequence'] ?? 0) <=> ($a['sequence'] ?? 0));
        $result = array_slice($result, 0, $limit);

        if (!empty($result)) {
            $shownBatchIds = array_values(array_filter(array_column($result, 'batch_id')));
            $minSeq        = null;

            if (!empty($shownBatchIds)) {
                // Every entry that can stand for a shown batch, as getRecentEntries() lists them: a
                // run's tagged entry may be off the index, and the next page must start below it too.
                $dbMin  = $this->telescopeQuery()
                    ->selectRaw('MIN(sequence) as min_seq')
                    ->whereIn('batch_id', $shownBatchIds)
                    ->where(fn ($q) => $q->where('should_display_on_index', 1)->orWhereExists($this->taggedAsJobRun()))
                    ->value('min_seq');
                $minSeq = $dbMin !== null ? (int) $dbMin : null;
            }

            foreach ($result as $e) {
                if (($e['batch_id'] ?? null) === null) {
                    $seq = $e['sequence'] ?? null;
                    if ($seq !== null && ($minSeq === null || $seq < $minSeq)) {
                        $minSeq = $seq;
                    }
                }
            }

            if ($minSeq !== null) {
                $result[count($result) - 1]['_batch_cursor'] = $minSeq;
            }
        }

        return [$this->attachBatchStats($this->asJobRuns($result)), $hasMore];
    }

    /**
     * The entry stands for a job's run (JobTag::RUN): one exact tag, looked up by the tags'
     * primary key for each entry asked about.
     *
     * `limit 1 offset 0` changes no result. It keeps PostgreSQL from answering the other way
     * round, by first collecting every run entry there is, which costs more with every job
     * that has run, where the list only asks about the few entries of one page.
     */
    private function taggedAsJobRun(): \Closure
    {
        return fn ($tags) => $tags->from('telescope_entries_tags')
            ->whereColumn('telescope_entries_tags.entry_uuid', 'telescope_entries.uuid')
            ->where('telescope_entries_tags.tag', JobTag::RUN)
            ->limit(1)
            ->offset(0);
    }

    /**
     * Shows a row that stands for a queued job's run as that job. Telescope stores a job's entry
     * in the batch that queued it, so the worker's batch has no entry of its own for the job that
     * ran there, and its row would be whatever else it holds: a job it queued, an exception, a
     * query. The row keeps its place in the list (sequence, time, cursor) and gains the run:
     * `run_batch_id` (the attempt's batch, which the timeline opens) and `run_attempt`.
     *
     * @param  list<array<string, mixed>>  $rows  formatted entries
     * @param  \Closure(array<string, mixed>): bool|null  $standsForBatch  which rows stand for their batch (all when null)
     * @return list<array<string, mixed>>
     */
    public function asJobRuns(array $rows, ?\Closure $standsForBatch = null): array
    {
        $runs = $this->correlation->runsIn(array_column($rows, 'batch_id'));
        if ($runs === []) {
            return $rows;
        }

        return array_map(function (array $row) use ($runs, $standsForBatch) {
            $run = $runs[$row['batch_id'] ?? ''] ?? null;
            if ($run === null || ($standsForBatch !== null && ! $standsForBatch($row))) {
                return $row;
            }

            return $this->runRow($run->job, $row['batch_id'], $run->attempt, array_intersect_key($row, array_flip([
                'sequence', '_batch_cursor', 'created_at', 'search_text', 'batch_stats',
            ])));
        }, $rows);
    }

    /**
     * A job's entry shown as one of its runs: the job, with the attempt's batch (`run_batch_id`,
     * which the timeline opens) and number (`run_attempt`).
     *
     * @param  array<string, mixed>  $keep  fields of the row it stands in for
     * @return array<string, mixed>
     */
    public function runRow(object $job, string $runBatchId, ?int $attempt, array $keep = []): array
    {
        return array_merge($this->formatter->formatEntry($job), $keep, [
            'run_batch_id' => $runBatchId,
            'run_attempt'  => $attempt,
        ]);
    }

    /**
     * Append per-batch non-hidden type counts to each entry that has a batch_id.
     */
    public function attachBatchStats(array $entries): array
    {
        // A job's run counts the run's batch, not the batch that queued the job.
        $batchOf  = fn (array $entry) => $entry['run_batch_id'] ?? $entry['batch_id'] ?? null;
        $batchIds = array_values(array_unique(array_filter(array_map($batchOf, $entries))));

        if (empty($batchIds)) {
            return $entries;
        }

        $rows = $this->telescopeQuery()
            ->selectRaw('batch_id, type, COUNT(*) as cnt')
            ->whereIn('batch_id', $batchIds)
            ->groupBy('batch_id', 'type')
            ->get();

        $lookup = [];
        foreach ($rows as $row) {
            $lookup[$row->batch_id][$row->type] = (int) $row->cnt;
        }

        return array_map(function (array $entry) use ($lookup, $batchOf) {
            if (($batch = $batchOf($entry)) && isset($lookup[$batch])) {
                $entry['batch_stats'] = $lookup[$batch];
            }
            return $entry;
        }, $entries);
    }

    /**
     * Build the complete batch-tree response payload for a given batch context.
     *
     * For async jobs ($context->isAsync() === true), the execution batch provides entries/stats
     * and the dispatch batch provides the root trigger (request/schedule/command) shown as primary.
     * For sync jobs / all other entry types, everything comes from the single batch.
     *
     * Returns null when no entries exist for the work batch.
     */
    public function buildBatchTree(BatchContext $context, int $limit): ?array
    {
        $batchId = $context->workBatchId();
        $total   = $this->telescopeQuery()->where('batch_id', $batchId)->count();

        if ($total === 0) {
            return null;
        }

        $entries = $this->telescopeQuery()
            ->where('batch_id', $batchId)
            ->orderBy('sequence', 'asc')
            ->limit($limit)
            ->get();

        // Primary entry resolution:
        // - Async job: the root trigger (request/schedule/command) that started the run, up
        //   through any jobs that queued it (JobCorrelation).
        // - Otherwise: find the highest-sequence primary-type entry in the work batch.
        $primaryTypes = ['request', 'job', 'command', 'schedule', 'exception'];

        if ($context->isAsync()) {
            [$primary] = $this->correlation->origin($context);
        }

        // Fallback for async (e.g. dispatch batch was pruned) or standard sync path.
        $primary ??= $this->telescopeQuery()
            ->where('batch_id', $batchId)
            ->whereIn('type', $primaryTypes)
            ->orderByDesc('sequence')
            ->first()
            ?? $entries->first(fn ($e) => (bool) ($e->should_display_on_index ?? 1))
            ?? $entries->first();

        $hashCounts = [];
        foreach ($entries as $e) {
            if ($e->type === 'query') {
                $c    = json_decode($e->content, true) ?? [];
                $hash = $c['hash'] ?? null;
                if ($hash) {
                    $hashCounts[$hash] = ($hashCounts[$hash] ?? 0) + 1;
                }
            }
        }

        $primaryUuid = $primary->uuid;
        $grouped     = $entries
            ->filter(fn ($e) => $e->uuid !== $primaryUuid)
            ->groupBy('type')
            ->map(fn ($group) => $group->map(fn ($e) => $this->formatter->formatEntryForTree($e, $hashCounts))->values())
            ->toArray();

        $queryEntries = $entries->filter(fn ($e) => $e->type === 'query');
        $totalDbMs    = 0;
        $slowCount    = 0;
        foreach ($queryEntries as $e) {
            $c = json_decode($e->content, true) ?? [];
            $totalDbMs += (float) ($c['time'] ?? 0);
            if (!empty($c['slow'])) $slowCount++;
        }

        return [
            'batch_id'         => $batchId,
            'dispatch_batch_id'=> $context->isAsync() ? $context->dispatchBatchId : null,
            'total'            => $total,
            'truncated'        => $total > $limit,
            'limit'            => $limit,
            'primary'          => $this->formatter->formatEntryWithSequence($primary),
            'grouped'          => $grouped,
            'query_summary'    => [
                'total_queries'    => $queryEntries->count(),
                'total_db_ms'      => round($totalDbMs, 2),
                'slow_count'       => $slowCount,
                'duplicate_groups' => count(array_filter($hashCounts, fn ($n) => $n >= 2)),
                'n_plus_one'       => count(array_filter($hashCounts, fn ($n) => $n >= 3)),
            ],
        ];
    }

    /**
     * Build the complete timeline (sequence) response payload for a given batch context.
     *
     * For async jobs, the execution batch provides the entries. The dispatch root trigger
     * (request/schedule/command) is prepended as the first timeline entry so the user can
     * see what initiated this job run.
     *
     * Returns null when no entries exist for the work batch.
     */
    public function buildSequence(BatchContext $context, int $limit): ?array
    {
        $batchId = $context->workBatchId();
        $total   = $this->telescopeQuery()->where('batch_id', $batchId)->count();

        if ($total === 0) {
            return null;
        }

        $entries = $this->telescopeQuery()
            ->where('batch_id', $batchId)
            ->orderBy('sequence', 'asc')
            ->limit($limit)
            ->get();

        $parseTs = fn ($ts) => DateTime::createFromFormat('Y-m-d H:i:s.u', (string) $ts)
            ?: DateTime::createFromFormat('Y-m-d H:i:s', (string) $ts)
            ?: new DateTime((string) $ts);

        $firstUs = (float) $parseTs($entries->first()->created_at)->format('U.u');
        $lastUs  = (float) $parseTs($entries->last()->created_at)->format('U.u');

        $hashCounts = [];
        foreach ($entries as $e) {
            if ($e->type === 'query') {
                $c = json_decode($e->content, true) ?? [];
                if ($hash = $c['hash'] ?? null) {
                    $hashCounts[$hash] = ($hashCounts[$hash] ?? 0) + 1;
                }
            }
        }

        // Primary: for async jobs the root trigger that started the run, up through the jobs
        // that queued it; otherwise highest-seq primary-type entry from work batch.
        $primaryTypes = ['request', 'job', 'command', 'schedule', 'exception'];
        [$rootTrigger, $parentJobs] = $context->isAsync() ? $this->correlation->origin($context) : [null, []];
        $run = $context->isAsync()
            ? $this->correlation->runIn($context->workBatchId(), $context->dispatchBatchId)
            : null;

        $primary = $rootTrigger
            ?? $entries->filter(fn ($e) => in_array($e->type, $primaryTypes))
                ->sortByDesc('sequence')
                ->first()
            ?? $entries->first();
        $primaryUuid = $primary?->uuid;

        [$entries, $spanOf, $depthOf] = $this->spanNesting($entries);

        $formatEntry = function ($entry, bool $isRootTrigger = false) use ($firstUs, $hashCounts, $parseTs, $spanOf, $depthOf) {
            $entryUs = (float) $parseTs($entry->created_at)->format('U.u');
            $deltaMs = max(0, round(($entryUs - $firstUs) * 1000, 1));
            $content = json_decode($entry->content, true) ?? [];

            $extra = [
                'delta_ms'        => $deltaMs,
                'duration_own_ms' => $this->formatter->extractOwnDuration($entry->type, $content),
                'origin'          => $this->formatter->extractOrigin($entry, $content),
                'is_slow'         => !empty($content['slow']),
                'memory_kb'       => isset($content['memory'])
                    ? (int) round((float) $content['memory'] * 1024)
                    : null,
                'traceparent'     => $content['traceparent'] ?? $content['trace_id'] ?? null,
                'is_root_trigger' => $isRootTrigger,
                'span_uuid'       => $spanOf[$entry->uuid] ?? null,
                'depth'           => $depthOf[$entry->uuid] ?? 0,
            ];

            if ($entry->type === 'job') {
                // How long the job itself waited on the queue, as JobTracer recorded it.
                $extra['queue_wait_ms'] = JobContent::queueWaitMs($content);
            }

            if ($entry->type === 'query') {
                $hash  = $content['hash'] ?? null;
                $count = $hash ? ($hashCounts[$hash] ?? 1) : 1;
                $extra['duplicate_count'] = $count;
                $extra['is_n_plus_one']   = $count >= 3;
            }

            return array_merge($this->formatter->formatEntryWithSequence($entry, true), $extra);
        };

        $formatted = $entries->map(fn ($entry) => $formatEntry($entry))->values()->toArray();

        // Prepend the root trigger as the first entry so it anchors the timeline.
        if ($rootTrigger) {
            array_unshift($formatted, $formatEntry($rootTrigger, true));
        }

        // Telescope stores created_at to the second, so the span between entries reads 0 or
        // 1000 ms for any short run. The request, command or job behind the batch carries its
        // own measured time (Lens adds it for commands and jobs: EntryDurations, JobTracer).
        $spanMs = max(0, round(($lastUs - $firstUs) * 1000, 1));
        $jobSummary = $run ? $this->jobSummary($run) : null;
        $timed = $context->isAsync()
            ? null
            : ($entries->firstWhere('type', 'request') ?? $entries->firstWhere('type', 'command'));
        $measuredMs = $context->isAsync()
            ? $jobSummary['run_duration_ms'] ?? null
            : ($timed ? $this->formatter->extractOwnDuration($timed->type, json_decode($timed->content, true) ?? []) : null);

        $totalDbMs = 0;
        $slowCount = 0;
        $peakMemoryKb = 0;
        $typeCounts = [];
        foreach ($entries as $e) {
            $c = json_decode($e->content, true) ?? [];
            $typeCounts[$e->type] = ($typeCounts[$e->type] ?? 0) + 1;
            if ($e->type === 'query') {
                $totalDbMs += (float) ($c['time'] ?? 0);
                if (!empty($c['slow'])) $slowCount++;
            }
            if (isset($c['memory'])) {
                $kb = (int) round((float) $c['memory'] * 1024);
                if ($kb > $peakMemoryKb) $peakMemoryKb = $kb;
            }
        }

        return [
            'batch_id'         => $batchId,
            'dispatch_batch_id'=> $context->isAsync() ? $context->dispatchBatchId : null,
            'total'            => $total,
            'truncated'        => $total > $limit,
            'limit'            => $limit,
            'primary_uuid'     => $primaryUuid,
            'route'            => $this->routeOf($primaryUuid),
            'duration_ms'      => $measuredMs ?? $spanMs,
            'duration_measured'=> $measuredMs !== null,
            'job'              => $jobSummary,
            'parent_jobs'      => array_map(fn ($job) => [
                'uuid' => $job->uuid,
                'name' => JobContent::name(json_decode((string) $job->content, true) ?? []),
            ], $parentJobs),
            'entries'          => $formatted,
            'summary'          => [
                'total_queries'    => $entries->where('type', 'query')->count(),
                'total_db_ms'      => round($totalDbMs, 2),
                'slow_count'       => $slowCount,
                'duplicate_groups' => count(array_filter($hashCounts, fn ($n) => $n >= 2)),
                'n_plus_one'       => count(array_filter($hashCounts, fn ($n) => $n >= 3)),
                'peak_memory_kb'   => $peakMemoryKb ?: null,
                'type_counts'      => $typeCounts,
            ],
        ];
    }

    /**
     * Which span each entry ran inside, how deep, and the entries in the order they ran.
     *
     * A span lists the entries queued while it ran, in queue order (SpanRecorder), and is
     * queued where it began. Spans are stored in queue order, so an inner span comes after
     * the outer one: going in sequence order, the innermost span is the last to claim an
     * entry. Telescope stores exceptions before every other entry, though, so an exception
     * reported inside a span would sit above it: it is moved back to where it ran.
     *
     * @param  \Illuminate\Support\Collection<int, object>  $entries  In sequence order.
     * @return array{0: \Illuminate\Support\Collection<int, object>, 1: array<string, string>, 2: array<string, int>}
     *         the entries in running order, uuid → span uuid, uuid → depth
     */
    private function spanNesting(\Illuminate\Support\Collection $entries): array
    {
        $children = [];
        $claimed  = [];
        foreach ($entries as $entry) {
            if ($entry->type !== SpanRecorder::TYPE) {
                continue;
            }
            $list = (json_decode((string) $entry->content, true) ?? [])['children'] ?? [];
            $children[$entry->uuid] = array_values(array_filter(is_array($list) ? $list : [], 'is_string'));
            foreach ($children[$entry->uuid] as $child) {
                if ($child !== $entry->uuid) {
                    $claimed[$child] = $entry->uuid;
                }
            }
        }

        if ($children === []) {
            return [$entries, [], array_fill_keys($entries->pluck('uuid')->all(), 0)];
        }

        $spanOf = [];
        foreach ($entries as $entry) {
            $span = $claimed[$entry->uuid] ?? null;
            if ($span !== null && isset($children[$span])) {
                $spanOf[$entry->uuid] = $span;
            }
        }

        $depthOf = [];
        foreach ($entries as $entry) {
            $depth = 0;
            for ($at = $spanOf[$entry->uuid] ?? null; $at !== null && $depth < 64; $at = $spanOf[$at] ?? null) {
                $depth++;
            }
            $depthOf[$entry->uuid] = $depth;
        }

        // Entries stored ahead of their span (exceptions) go back to where they ran: after
        // the entry that ran just before them in the span, or first in it.
        $order = $entries->values()->all();
        $index = fn (array $list) => array_flip(array_map(fn ($e) => $e->uuid, $list));
        $at    = $index($order);
        $early = array_values(array_filter($order, fn ($e) => isset($spanOf[$e->uuid]) && $at[$e->uuid] < $at[$spanOf[$e->uuid]]));
        if ($early !== []) {
            $earlyIds = array_flip(array_map(fn ($e) => $e->uuid, $early));
            $order    = array_values(array_filter($order, fn ($e) => ! isset($earlyIds[$e->uuid])));
            foreach ($early as $entry) {
                $at       = $index($order);
                $siblings = $children[$spanOf[$entry->uuid]];
                $after    = $spanOf[$entry->uuid];
                foreach (array_slice($siblings, 0, (int) array_search($entry->uuid, $siblings, true)) as $before) {
                    if (isset($at[$before])) {
                        $after = $before;
                    }
                }
                array_splice($order, $at[$after] + 1, 0, [$entry]);
            }
        }

        return [collect($order), $spanOf, $depthOf];
    }

    /**
     * The job whose run the timeline shows: what it is, how its attempts went and where each
     * ran, how long this run waited and took. The failure message stays out: it is in the job
     * entry itself.
     */
    private function jobSummary(JobRun $run): array
    {
        $job      = $run->job;
        $content  = json_decode((string) $job->content, true) ?? [];
        $recorded = JobContent::attempts($content);
        $ranIn    = $this->correlation->runsOf($job->uuid, array_column($recorded, 'attempt'));
        $attempts = array_map(fn (array $attempt) => $attempt + ['batch_id' => $ranIn[$attempt['attempt']] ?? null], $recorded);
        // This batch's attempt; an untagged (older) run is the one that finished the job.
        $thisRun  = $run->attempt !== null
            ? collect($attempts)->firstWhere('attempt', $run->attempt)
            : null;
        $duration = isset($content['duration']) ? (float) $content['duration'] : null;

        return [
            'run_attempt'     => $run->attempt ?? $content['attempt'] ?? null,
            'run_duration_ms' => $thisRun !== null ? ($thisRun['duration_ms'] ?? null) : $duration,
            'run_wait_ms'     => $thisRun !== null ? ($thisRun['wait_ms'] ?? null) : JobContent::queueWaitMs($content),

            'uuid'          => $job->uuid,
            'name'          => JobContent::name($content),
            'status'        => $content['status'] ?? null,
            'connection'    => $content['connection'] ?? null,
            'queue'         => $content['queue'] ?? null,
            'attempt'       => $content['attempt'] ?? null,
            'duration_ms'   => $duration,
            'queue_wait_ms' => JobContent::queueWaitMs($content),
            'attempts'      => $attempts,
        ];
    }

    /**
     * The route a request ran on, from the `route:METHOD /pattern` tag Performance recording
     * puts on it: what the Performance page groups by. Null for anything but a tagged request.
     *
     * @return array{method: string, route: string}|null
     */
    private function routeOf(?string $uuid): ?array
    {
        if ($uuid === null) {
            return null;
        }

        try {
            $tag = $this->telescopeQuery('telescope_entries_tags')
                ->where('entry_uuid', $uuid)
                ->where('tag', 'like', RouteTag::PREFIX . '%')
                ->value('tag');
        } catch (\Throwable) {
            return null;
        }

        if (! is_string($tag) || preg_match('/^' . preg_quote(RouteTag::PREFIX, '/') . '([A-Z]+) (\/.*)$/', $tag, $m) !== 1) {
            return null;
        }

        return ['method' => $m[1], 'route' => $m[2]];
    }
}
