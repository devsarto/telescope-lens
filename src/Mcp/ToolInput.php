<?php

namespace DevSarto\TelescopeLens\Mcp;

use InvalidArgumentException;

/** Checks the arguments several MCP tools share. Each throws InvalidArgumentException. */
class ToolInput
{
    public static function limit(mixed $value, int $default): int
    {
        $max = max(1, (int) config('telescope-lens.mcp.max_results', 100));

        if ($value === null || $value === '') {
            return min($default, $max);
        }

        $int = (int) $value;
        if ($int < 1) {
            throw new InvalidArgumentException('limit must be >= 1.');
        }

        return min($int, $max);
    }

    public static function issueId(array $input, string $tool): int
    {
        $id = $input['id'] ?? null;

        if (! is_int($id) && ! (is_string($id) && ctype_digit($id))) {
            throw new InvalidArgumentException("id (a positive integer) is required for {$tool}.");
        }

        return (int) $id;
    }

    public static function batchId(array $input, string $toolName): string
    {
        $batchId = trim((string) ($input['batch_id'] ?? ''));
        if ($batchId === '') {
            throw new InvalidArgumentException("batch_id is required for {$toolName}.");
        }
        if (strlen($batchId) > 100) {
            throw new InvalidArgumentException('batch_id must not exceed 100 characters.');
        }
        return $batchId;
    }
}
