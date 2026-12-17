<?php

namespace DevSarto\TelescopeLens\Mcp\Tools;

use DevSarto\TelescopeLens\Dtos\BatchContext;
use DevSarto\TelescopeLens\Mcp\EntryText;
use DevSarto\TelescopeLens\Mcp\Tool;
use DevSarto\TelescopeLens\Mcp\ToolInput;
use DevSarto\TelescopeLens\Services\BatchViewService;

class GetSequenceTool implements Tool
{
    public function __construct(
        private readonly BatchViewService $batchViewService,
    ) {
    }

    public static function definition(): array
    {
        return [
            'name'        => 'get_sequence',
            'description' => 'Return the full chronological timeline of a request lifecycle (all entries for a batch_id ordered by sequence), including per-entry delta_ms from request start, N+1 query detection, slow query flags, and a summary of total DB time.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'batch_id' => ['type' => 'string', 'description' => 'The batch_id to inspect'],
                    'limit'    => ['type' => 'integer', 'description' => 'Max entries to return (default 100)'],
                    'format'   => ['type' => 'string', 'description' => 'Response format: "text" (default) or "json"'],
                ],
                'required' => ['batch_id'],
            ],
        ];
    }

    public function handle(array $input): string
    {
        $batchId = ToolInput::batchId($input, 'get_sequence');

        $limit  = ToolInput::limit($input['limit'] ?? 100, 100);
        $result = $this->batchViewService->buildSequence(BatchContext::fromIds($batchId), $limit);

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
            '',
        ];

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
}
