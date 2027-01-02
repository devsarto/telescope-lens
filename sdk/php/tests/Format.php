<?php

namespace Lens\Tests;

use PHPUnit\Framework\Assert;

/** The rules of protocol/README.md, written a second time to check what Message makes. */
final class Format
{
    private const MS = 31_536_000_000;

    private const MESSAGE = ['id' => 32, 'kind' => 7, 'trace' => 32, 'name' => 200, 'path' => 1000, 'outcome' => 7, 'user' => 200];

    /** @return array the message, decoded */
    public static function check(?string $line): array
    {
        Assert::assertNotNull($line);
        Assert::assertLessThanOrEqual(1024 * 1024, strlen($line));
        Assert::assertStringNotContainsString("\n", $line);
        $m = json_decode($line, true, 512, JSON_THROW_ON_ERROR);

        Assert::assertSame(1, $m['v']);
        Assert::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $m['id']);
        Assert::assertContains($m['kind'], ['request', 'job', 'command', 'cron', 'error']);
        self::number($m['time'], 1_000_000_000_000, 9_999_999_999_999);
        self::texts($m, self::MESSAGE);
        self::texts($m['app'], ['release' => 200, 'environment' => 100, 'host' => 100, 'language' => 100, 'framework' => 100]);
        if (isset($m['app']['commit'])) {
            Assert::assertMatchesRegularExpression('/^([0-9a-f]{40}|[0-9a-f]{64})$/D', $m['app']['commit']);
            Assert::assertDoesNotMatchRegularExpression('/^([0-9a-f]{40}|[0-9a-f]{64})$/D', $m['app']['release']);
        }
        self::texts($m['app']['sdk'], ['name' => 100, 'version' => 100]);
        Assert::assertArrayHasKey('name', $m['app']['sdk']);
        Assert::assertArrayHasKey('version', $m['app']['sdk']);
        if (isset($m['trace'])) {
            Assert::assertMatchesRegularExpression('/^(?!0+$)[0-9a-f]{32}$/D', $m['trace']);
        }
        if ($m['kind'] === 'error') {
            Assert::assertNotEmpty($m['errors']);
            Assert::assertSame([], array_intersect(['outcome', 'ms', 'status'], array_keys($m)));
        } else {
            Assert::assertArrayHasKey('name', $m);
            Assert::assertContains($m['outcome'], in_array($m['kind'], ['job', 'cron']) ? ['ok', 'failed', 'skipped'] : ['ok', 'failed']);
            self::number($m['ms'], 0, self::MS);
        }
        if ($m['kind'] === 'request') {
            self::number($m['status'], 100, 599);
        }
        if (isset($m['input'])) {
            Assert::assertStringContainsString('"input":{', $line);
            $input = json_encode((object) $m['input'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            Assert::assertLessThanOrEqual(16 * 1024, strlen($input));
            Assert::assertNotNull(json_decode($input, true, 20), 'input is more than 20 levels deep');
        }
        self::more($m, 64 * 1024);
        self::errors($m['errors'] ?? []);
        self::facts($m, $line);
        self::details($m);

        return $m;
    }

    private static function more(array $of, int $limit): void
    {
        if (isset($of['more'])) {
            $more = json_encode((object) $of['more'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            Assert::assertLessThanOrEqual($limit, strlen($more));
            Assert::assertNotSame('{}', $more);
            Assert::assertNotNull(json_decode($more, true, 20), 'more than 20 levels deep');
        }
    }

    private static function facts(array $m, string $line): void
    {
        if (! isset($m['facts'])) {
            return;
        }
        Assert::assertIsObject(json_decode($line)->facts);
        Assert::assertLessThanOrEqual(20, count($m['facts']));
        foreach ($m['facts'] as $name => $value) {
            Assert::assertTrue(is_scalar($value) && $value !== '');
            self::texts(['name' => (string) $name, 'value' => is_string($value) ? $value : json_encode($value)], ['name' => 50, 'value' => 200]);
        }
    }

    private static function errors(array $errors): void
    {
        Assert::assertLessThanOrEqual(10, count($errors));
        foreach ($errors as $error) {
            Assert::assertArrayHasKey('class', $error);
            self::texts($error, ['class' => 300, 'message' => 2000]);
            Assert::assertLessThanOrEqual(100, count($error['frames'] ?? []));
            foreach ($error['frames'] ?? [] as $frame) {
                self::texts($frame, ['file' => 1000, 'function' => 300, 'code' => 4000]);
                Assert::assertSame(isset($frame['code']), isset($frame['code_from']));
                self::number($frame['code_from'] ?? 1, 1, 1_000_000_000);
                self::number($frame['line'] ?? 0, 0, 1_000_000_000);
                self::number($frame['column'] ?? 0, 0, 1_000_000_000);
            }
        }
    }

    private static function details(array $m): void
    {
        Assert::assertLessThanOrEqual(200, count($m['queries'] ?? []));
        foreach ($m['queries'] ?? [] as $query) {
            Assert::assertArrayHasKey('sql', $query);
            self::texts($query, ['sql' => 2000, 'file' => 1000, 'connection' => 200]);
            self::number($query['line'] ?? 0, 0, 1_000_000_000);
            self::number($query['n'], 1, 1_000_000_000);
            self::number($query['ms'] ?? 0, 0, self::MS);
        }
        Assert::assertLessThanOrEqual(500, count($m['timeline'] ?? []));
        foreach ($m['timeline'] ?? [] as $step) {
            Assert::assertArrayHasKey('type', $step);
            self::texts($step, ['type' => 50, 'text' => 1000]);
            self::more($step, 16 * 1024);
            self::number($step['at'] ?? 0, -self::MS, self::MS);
            self::number($step['ms'] ?? 0, 0, self::MS);
            if ($step['type'] === 'query' || $step['type'] === 'error') {
                self::number($step['ref'], 0, count($m[$step['type'] === 'query' ? 'queries' : 'errors']) - 1);
            }
        }
    }

    private static function texts(array $fields, array $limits): void
    {
        foreach (array_intersect_key($limits, $fields) as $name => $limit) {
            Assert::assertIsString($fields[$name]);
            Assert::assertNotSame('', $fields[$name], $name);
            Assert::assertLessThanOrEqual($limit, strlen($fields[$name]), $name);
        }
    }

    private static function number(mixed $value, int $min, int $max): void
    {
        Assert::assertTrue(is_int($value) || is_float($value));
        Assert::assertGreaterThanOrEqual($min, $value);
        Assert::assertLessThanOrEqual($max, $value);
    }
}
