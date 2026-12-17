<?php

use DevSarto\TelescopeLens\Mcp\Tool;
use DevSarto\TelescopeLens\Mcp\ToolRegistry;

it('lists each tool once, by a name it answers to', function () {
    $names = array_column(app(ToolRegistry::class)->definitions(), 'name');

    expect($names)->toHaveCount(count(ToolRegistry::TOOLS))
        ->and(array_unique($names))->toHaveCount(count($names));

    foreach (ToolRegistry::TOOLS as $tool) {
        expect(is_subclass_of($tool, Tool::class))->toBeTrue("{$tool} implements Tool");
    }
});

it('refuses a tool it does not have', function () {
    expect(fn () => app(ToolRegistry::class)->handle('drop_tables', []))
        ->toThrow(RuntimeException::class, 'Unknown tool: drop_tables');
});
