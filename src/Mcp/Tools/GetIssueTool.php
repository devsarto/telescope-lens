<?php

namespace DevSarto\TelescopeLens\Mcp\Tools;

use DevSarto\TelescopeLens\Mcp\IssueAccess;
use DevSarto\TelescopeLens\Mcp\Tool;
use DevSarto\TelescopeLens\Mcp\ToolInput;

class GetIssueTool implements Tool
{
    public static function definition(): array
    {
        return [
            'name'        => 'get_issue',
            'description' => 'Get one issue by id: message, where it is thrown, stack trace with application frames marked, the code around the throw site, counts, releases, hourly trend and recent occurrences. Each occurrence has a batch_id you can pass to get_batch or get_sequence to see the full request.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'id'     => ['type' => 'integer', 'description' => 'Issue id, from list_issues'],
                    'format' => ['type' => 'string',  'description' => 'Response format: "text" (default) or "json"'],
                ],
                'required' => ['id'],
            ],
        ];
    }

    public function handle(array $input): string
    {
        $id    = ToolInput::issueId($input, 'get_issue');
        $issue = IssueAccess::repository()->find($id);

        if ($issue === null) {
            return "Issue #{$id} not found.";
        }

        $sample = $issue['sample'] ?? [];
        $lines  = [
            sprintf('Issue #%d [%s] — %s', $issue['id'], $issue['status'], $issue['exception_class']),
            'Message: ' . $issue['message'],
            'Environment: ' . $issue['environment'],
            sprintf('Occurrences: %d · Users affected: %d · Regressions: %d', $issue['occurrences'], $issue['users_affected'], $issue['regressions'] ?? 0),
            sprintf('First seen: %s%s', $issue['first_seen_at'], $issue['first_release'] ? " (release {$issue['first_release']})" : ''),
            sprintf('Last seen:  %s%s', $issue['last_seen_at'], $issue['last_release'] ? " (release {$issue['last_release']})" : ''),
        ];

        if ($issue['culprit']) {
            $lines[] = 'While: ' . $issue['culprit'];
        }
        $throw = $sample['frames'][0] ?? null;
        if ($issue['file']) {
            $inVendor = $throw && empty($throw['in_app']) && ($throw['file'] ?? null) !== $issue['file'];
            $lines[]  = ($inVendor ? 'In application code: ' : 'Thrown at: ') . $issue['file'] . ':' . $issue['line'];
            if ($inVendor) {
                $lines[] = 'Thrown at: ' . $throw['file'] . ':' . ($throw['line'] ?? '?');
            }
        }
        if (! empty($sample['request']['action'])) {
            $lines[] = 'Action: ' . $sample['request']['action'];
        }

        $lines[] = 'Last 24h by hour (oldest → now): ' . implode(' ', $issue['hourly'] ?? []);

        if (! empty($sample['line_preview'])) {
            $lines[] = '';
            $lines[] = 'Code:';
            foreach ($sample['line_preview'] as $n => $code) {
                $lines[] = sprintf('%s %5d | %s', (int) $n === (int) ($throw['line'] ?? $issue['line']) ? '>' : ' ', $n, $code);
            }
        }

        if (! empty($sample['frames'])) {
            $lines[] = '';
            $lines[] = sprintf('Stack trace (%d of %d frames; * = application code):', count($sample['frames']), $sample['frames_total'] ?? count($sample['frames']));
            foreach ($sample['frames'] as $frame) {
                $lines[] = sprintf(
                    ' %s %s:%s%s',
                    ! empty($frame['in_app']) ? '*' : ' ',
                    $frame['file'] ?? '?', $frame['line'] ?? '?',
                    ! empty($frame['symbol']) ? '  ' . $frame['symbol'] : ''
                );
            }
        }

        if (! empty($issue['events'])) {
            $lines[] = '';
            $lines[] = 'Recent occurrences:';
            foreach (array_slice($issue['events'], 0, 10) as $event) {
                $lines[] = sprintf(
                    ' - %s%s%s%s',
                    $event['occurred_at'],
                    $event['culprit'] ? ' · ' . $event['culprit'] : '',
                    $event['user_id'] ? ' · user ' . $event['user_id'] : '',
                    $event['in_telescope'] && $event['batch_id'] ? ' · batch_id ' . $event['batch_id'] : ' · (pruned from Telescope)'
                );
            }
        }

        if (! empty($issue['ai_analysis'])) {
            $lines[] = '';
            $lines[] = 'Stored AI analysis (' . $issue['ai_analysed_at'] . '):';
            $lines[] = $issue['ai_analysis'];
        }

        return implode("\n", $lines);
    }
}
