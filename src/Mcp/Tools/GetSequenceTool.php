<?php

namespace DevSarto\TelescopeLens\Mcp\Tools;

use DevSarto\TelescopeLens\Mcp\EntryText;
use DevSarto\TelescopeLens\Mcp\Tool;
use DevSarto\TelescopeLens\Mcp\ToolInput;
use DevSarto\TelescopeLens\Services\BatchViewService;
use DevSarto\TelescopeLens\Services\Tracing\JobCorrelation;

class GetSequenceTool implements Tool
{
    public function __construct(
        private readonly BatchViewService $batchViewService,
        private readonly JobCorrelation   $correlation,
    ) {
    }

    public static function definition(): array
    {
        return [
            'name'        => 'get_sequence',
            'description' => 'Return the full chronological timeline of a request lifecycle (all entries for a batch_id ordered by sequence), including per-entry delta_ms from request start, N+1 query detection, slow query flags, and a summary of total DB time. For a queued job\'s run (its worker batch_id, or the job entry\'s job_uuid) it also names the job, its attempts and queue wait, and the request, command or jobs that queued it.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'batch_id' => ['type' => 'string', 'description' => 'The batch_id to inspect (give this or job_uuid)'],
                    'job_uuid' => ['type' => 'string', 'description' => 'A job entry\'s uuid: shows the run of that job, wherever it was queued'],
                    'limit'    => ['type' => 'integer', 'description' => 'Max entries to return (default 100)'],
                    'format'   => ['type' => 'string', 'description' => 'Response format: "text" (default) or "json"'],
                ],
                'required' => [],
            ],
        ];
    }

    public function handle(array $input): string
    {
        $jobUuid = ToolInput::uuid($input, 'job_uuid', 'get_sequence', optional: true);
        if ($jobUuid !== null) {
            $context = $this->correlation->forJob($jobUuid);
            if ($context === null) {
                return "No job entry found with UUID: {$jobUuid}";
            }
            $batchId = $context->workBatchId();
        } else {
            $batchId = ToolInput::batchId($input, 'get_sequence');
            $context = $this->correlation->forBatch($batchId);
        }

        $limit  = ToolInput::limit($input['limit'] ?? 100, 100);
        $result = $this->batchViewService->buildSequence($context, $limit);

        if ($result === null) {
            return "No entries found for batch_id: {$batchId}";
        }

        $summary = $result['summary'] ?? [];
        $lines = [
            "Sequence for batch: {$batchId}",
            str_repeat('─', 60),
            sprintf(
                'Total entries: %d | Duration: %sms | DB queries: %d | DB time: %sms | Slow: %d | N+1: %d',
                $result['total'],
                $result['duration_ms'] ?? 0,
                $summary['total_queries'] ?? 0,
                $summary['total_db_ms'] ?? 0,
                $summary['slow_count'] ?? 0,
                $summary['n_plus_one'] ?? 0,
            ),
        ];
        $lines = [...$lines, ...$this->jobLines($result), ''];

        foreach ($result['entries'] as $i => $e) {
            $n       = $i + 1;
            $type    = strtoupper($e['type'] ?? '?');
            $uuid    = $e['uuid'] ?? '';
            $delta   = $e['delta_ms'] ?? 0;
            $flags   = [];
            if (!empty($e['is_slow']))      $flags[] = 'SLOW';
            if (!empty($e['is_n_plus_one'])) $flags[] = 'N+1(' . ($e['duplicate_count'] ?? '') . ')';
            $flagStr = $flags ? ' [' . implode(' ', $flags) . ']' : '';

            $summary_line = EntryText::summary($e);

            $lines[] = "[{$n}] +{$delta}ms  {$type}{$flagStr}";
            $lines[] = "     UUID: {$uuid}";
            if ($summary_line) {
                $lines[] = "     {$summary_line}";
            }
            $lines[] = '';
        }

        if ($result['truncated'] ?? false) {
            $lines[] = "[truncated at {$limit} entries]";
        }

        return implode("\n", $lines);
    }

    /**
     * The queued job behind a worker's batch, and what queued it.
     *
     * @return list<string>
     */
    private function jobLines(array $result): array
    {
        $job = $result['job'] ?? null;
        if (! is_array($job)) {
            return [];
        }

        $lines = [sprintf(
            'Job: %s [%s] on %s/%s | attempt %s | waited %s | ran %s',
            $job['name'] ?? '?', $job['status'] ?? '?', $job['connection'] ?? '?', $job['queue'] ?? '?',
            $job['attempt'] ?? '?',
            isset($job['queue_wait_ms']) ? $job['queue_wait_ms'] . 'ms' : 'unknown',
            isset($job['duration_ms']) ? $job['duration_ms'] . 'ms' : 'unknown',
        )];
        $lines[] = "     Job UUID: {$job['uuid']}";

        $queuedBy = array_filter(array_column((array) ($result['parent_jobs'] ?? []), 'name'));
        if ($queuedBy !== []) {
            $lines[] = '     Queued by jobs: ' . implode(' ← ', $queuedBy);
        }
        if (! empty($result['entries'][0]['is_root_trigger'])) {
            $lines[] = '     Triggered by the entry marked [1] below';
        }
        foreach (EntryText::attemptLines((array) ($job['attempts'] ?? [])) as $line) {
            $lines[] = '   ' . $line;
        }

        return $lines;
    }
}
