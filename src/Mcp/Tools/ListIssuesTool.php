<?php

namespace DevSarto\TelescopeLens\Mcp\Tools;

use DevSarto\TelescopeLens\Mcp\IssueAccess;
use DevSarto\TelescopeLens\Mcp\Tool;
use DevSarto\TelescopeLens\Mcp\ToolInput;
use DevSarto\TelescopeLens\Services\Issues\IssueRecorder;
use InvalidArgumentException;

class ListIssuesTool implements Tool
{
    public static function definition(): array
    {
        return [
            'name'        => 'list_issues',
            'description' => 'List issues: exceptions grouped by root cause, with occurrence and affected-user counts and a status (unresolved, resolved, ignored). Start here to see what is broken in the application right now. Unlike get_recent_exceptions, issues are kept after Telescope prunes its entries.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'status' => ['type' => 'string',  'description' => 'unresolved (default), resolved, ignored or all'],
                    'search' => ['type' => 'string',  'description' => 'Match exception class, message, route / job, or file'],
                    'sort'   => ['type' => 'string',  'description' => 'last_seen (default), first_seen, occurrences or users'],
                    'limit'  => ['type' => 'integer', 'description' => 'Max results (default 20)'],
                    'format' => ['type' => 'string',  'description' => 'Response format: "text" (default) or "json"'],
                ],
            ],
        ];
    }

    public function handle(array $input): string
    {
        $status = strtolower((string) ($input['status'] ?? IssueRecorder::STATUS_UNRESOLVED));
        if (! in_array($status, [...IssueRecorder::STATUSES, 'all'], true)) {
            throw new InvalidArgumentException('status must be unresolved, resolved, ignored or all.');
        }

        $result = IssueAccess::repository()->list([
            'status'   => $status,
            'q'        => (string) ($input['search'] ?? ''),
            'sort'     => (string) ($input['sort'] ?? 'last_seen'),
            'per_page' => ToolInput::limit($input['limit'] ?? 20, 20),
        ]);

        $counts = $result['counts'];
        $lines  = [sprintf(
            'Issues — %d unresolved, %d resolved, %d ignored. Showing %d of %d (%s).',
            $counts['unresolved'] ?? 0, $counts['resolved'] ?? 0, $counts['ignored'] ?? 0,
            count($result['issues']), $result['total'], $status
        )];

        if ($result['issues'] === []) {
            $lines[] = $status === 'unresolved' ? 'No open issues.' : 'No issues match.';
        }

        foreach ($result['issues'] as $issue) {
            $flag    = $issue['is_regression'] ? ' REGRESSION' : ($issue['is_new'] ? ' NEW' : '');
            $lines[] = '';
            $lines[] = sprintf('#%d [%s%s] %s: %s', $issue['id'], $issue['status'], $flag, $issue['exception_class'], mb_substr((string) $issue['message'], 0, 200));
            $lines[] = sprintf(
                '   %s%s — %d events, %d users, last seen %s, first seen %s',
                $issue['culprit'] ? $issue['culprit'] . ' · ' : '',
                $issue['file'] ? $issue['file'] . ':' . $issue['line'] : 'unknown location',
                $issue['occurrences'], $issue['users_affected'], $issue['last_seen_at'], $issue['first_seen_at']
            );
        }

        return implode("\n", $lines);
    }
}
