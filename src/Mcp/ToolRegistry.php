<?php

namespace DevSarto\TelescopeLens\Mcp;

use DevSarto\TelescopeLens\Mcp\Tools\FindSimilarBatchesTool;
use DevSarto\TelescopeLens\Mcp\Tools\GetBatchTool;
use DevSarto\TelescopeLens\Mcp\Tools\GetEntryTool;
use DevSarto\TelescopeLens\Mcp\Tools\GetIssueTool;
use DevSarto\TelescopeLens\Mcp\Tools\GetSequenceTool;
use DevSarto\TelescopeLens\Mcp\Tools\ListEntryTypesTool;
use DevSarto\TelescopeLens\Mcp\Tools\ListIssuesTool;
use DevSarto\TelescopeLens\Mcp\Tools\RecentExceptionsTool;
use DevSarto\TelescopeLens\Mcp\Tools\SearchEntriesTool;
use DevSarto\TelescopeLens\Mcp\Tools\SlowQueriesTool;
use DevSarto\TelescopeLens\Mcp\Tools\UpdateIssueStatusTool;
use DevSarto\TelescopeLens\Mcp\Tools\WriteFailingTestTool;
use RuntimeException;

/**
 * The MCP tools, listed once: tools/list and tools/call both read this list, so the
 * two cannot drift apart. A tool is built only when it is called.
 */
class ToolRegistry
{
    /** @var list<class-string<Tool>> */
    public const TOOLS = [
        SearchEntriesTool::class,
        GetEntryTool::class,
        RecentExceptionsTool::class,
        ListEntryTypesTool::class,
        GetBatchTool::class,
        GetSequenceTool::class,
        SlowQueriesTool::class,
        FindSimilarBatchesTool::class,
        ListIssuesTool::class,
        GetIssueTool::class,
        UpdateIssueStatusTool::class,
        WriteFailingTestTool::class,
    ];

    /** @return list<array> */
    public function definitions(): array
    {
        return array_map(fn (string $tool) => $tool::definition(), self::TOOLS);
    }

    public function handle(string $name, array $input): string
    {
        foreach (self::TOOLS as $tool) {
            if ($tool::definition()['name'] === $name) {
                return app($tool)->handle($input);
            }
        }

        throw new RuntimeException("Unknown tool: {$name}", -32601);
    }
}
