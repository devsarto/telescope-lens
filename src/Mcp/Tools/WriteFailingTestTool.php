<?php

namespace DevSarto\TelescopeLens\Mcp\Tools;

use DevSarto\TelescopeLens\Mcp\IssueAccess;
use DevSarto\TelescopeLens\Mcp\Tool;
use DevSarto\TelescopeLens\Mcp\ToolInput;
use DevSarto\TelescopeLens\Services\Issues\FailingTestWriter;

class WriteFailingTestTool implements Tool
{
    public function __construct(
        private readonly FailingTestWriter $writer,
    ) {
    }

    public static function definition(): array
    {
        return [
            'name'        => 'write_failing_test',
            'description' => 'Write a Pest test that reproduces an issue: it replays the recorded HTTP request (method, URI, payload) or artisan command, lists the SQL queries that ran so you know what data to seed, and fails while the issue\'s exception is still reported. Where it needs a person first (a signed-in user, a pruned occurrence) it is marked incomplete and says why. Save it under tests/, run it to see it fail, fix the bug, run it again. Returns PHP source; writes no file.',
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
        $id = ToolInput::issueId($input, 'write_failing_test');
        IssueAccess::repository();

        return $this->writer->write($id) ?? "Issue #{$id} not found.";
    }
}
