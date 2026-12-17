<?php

namespace DevSarto\TelescopeLens\Mcp;

/**
 * One MCP tool: what it is called and accepts (static, so listing tools builds nothing),
 * and what it does. Throw InvalidArgumentException for bad input.
 */
interface Tool
{
    /** @return array{name: string, description: string, inputSchema: array} */
    public static function definition(): array;

    public function handle(array $input): string;
}
