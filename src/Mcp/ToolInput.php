<?php

namespace DevSarto\TelescopeLens\Mcp;

use Illuminate\Support\Str;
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

    /** A Telescope entry uuid under $key; required unless $optional, then null when absent. */
    public static function uuid(array $input, string $key, string $toolName, bool $optional = false): ?string
    {
        $uuid = trim((string) ($input[$key] ?? ''));
        if ($uuid === '') {
            if ($optional) {
                return null;
            }
            throw new InvalidArgumentException("{$key} is required for {$toolName}.");
        }
        if (strlen($uuid) > 36 || ! Str::isUuid($uuid)) {
            throw new InvalidArgumentException("{$key} must be a valid UUID (e.g. 550e8400-e29b-41d4-a716-446655440000).");
        }

        return $uuid;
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
