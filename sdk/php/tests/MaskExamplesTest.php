<?php

namespace Lens\Tests;

use Lens\Mask;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The core masks what a browser sends by the same rules. Both are tested with protocol/masking.json. */
final class MaskExamplesTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function examples(): array
    {
        $examples = json_decode((string) file_get_contents(__DIR__ . '/../../../protocol/masking.json'), true, 512, JSON_THROW_ON_ERROR);

        return array_combine(
            array_map(static fn (int $n, array $example): string => "{$n}: {$example['text']}", array_keys($examples), $examples),
            array_map(static fn (array $example): array => [$example['text'], $example['masked']], $examples),
        );
    }

    #[DataProvider('examples')]
    public function test_an_example(string $text, string $masked): void
    {
        self::assertSame($masked, Mask::text($text, 2000));
    }
}
