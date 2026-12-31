<?php

use DevSarto\TelescopeLens\Mcp\EntryText;
use DevSarto\TelescopeLens\Support\Text;
use DevSarto\TelescopeLens\Traits\GeneratesSearchText;

it('never cuts a character in half', function (int $bytes) {
    $cut = Text::cut('مرحبا — 日本語 🚀', $bytes);

    expect(mb_check_encoding($cut, 'UTF-8'))->toBeTrue()
        ->and(strlen($cut))->toBeLessThanOrEqual($bytes)
        ->and(json_encode($cut))->not->toBeFalse();
})->with(range(1, 30));

it('leaves a text that fits as it is', function () {
    expect(Text::cut('short', 5))->toBe('short')->and(Text::cut('', 5))->toBe('');
});

it('keeps MCP summaries and search text valid UTF-8', function (string $type, string $key) {
    // One leading byte moves every two-byte letter off the cut's even offset.
    $content = [$key => 'x' . str_repeat('خ', 600), 'class' => 'E', 'level' => 'error', 'time' => 1];
    $indexer = new class { use GeneratesSearchText { generateSearchText as public; } };

    expect(json_encode(EntryText::summary(['type' => $type, 'content' => $content])))->not->toBeFalse()
        ->and(json_encode($indexer->generateSearchText((object) ['type' => $type, 'content' => json_encode($content)])))->not->toBeFalse();
})->with([['exception', 'message'], ['query', 'sql'], ['log', 'message']]);
