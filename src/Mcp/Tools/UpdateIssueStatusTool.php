<?php

namespace DevSarto\TelescopeLens\Mcp\Tools;

use DevSarto\TelescopeLens\Mcp\IssueAccess;
use DevSarto\TelescopeLens\Mcp\Tool;
use DevSarto\TelescopeLens\Mcp\ToolInput;
use DevSarto\TelescopeLens\Services\Issues\IssueRecorder;
use InvalidArgumentException;
use RuntimeException;

class UpdateIssueStatusTool implements Tool
{
    public static function definition(): array
    {
        return [
            'name'        => 'update_issue_status',
            'description' => 'Mark an issue resolved (after the fix is in place), ignored (expected noise — stops alerts), or unresolved. A resolved issue reopens by itself and alerts as a regression if the exception happens again.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'id'     => ['type' => 'integer', 'description' => 'Issue id, from list_issues'],
                    'status' => ['type' => 'string',  'description' => 'resolved, ignored or unresolved'],
                    'format' => ['type' => 'string',  'description' => 'Response format: "text" (default) or "json"'],
                ],
                'required' => ['id', 'status'],
            ],
        ];
    }

    public function handle(array $input): string
    {
        if (! config('telescope-lens.mcp.allow_writes', false)) {
            throw new RuntimeException('Changing issues over MCP is disabled (telescope-lens.mcp.allow_writes).');
        }

        $id     = ToolInput::issueId($input, 'update_issue_status');
        $status = strtolower((string) ($input['status'] ?? ''));

        if (! in_array($status, IssueRecorder::STATUSES, true)) {
            throw new InvalidArgumentException('status must be resolved, ignored or unresolved.');
        }

        $issue = IssueAccess::repository()->setStatus($id, $status, 'mcp');

        return $issue === null
            ? "Issue #{$id} not found."
            : "Issue #{$id} ({$issue['exception_class']}) is now {$issue['status']}.";
    }
}
