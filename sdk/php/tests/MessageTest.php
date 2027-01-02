<?php

namespace Lens\Tests;

use Lens\Mask;
use Lens\Message;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MessageTest extends TestCase
{
    private const APP = ['release' => '1.4.0', 'environment' => 'production', 'sdk' => ['name' => 'lens-php', 'version' => '2.0.0']];

    /** Every message made here is also read by the core's own parser: see check-with-core.sh. */
    private static function make(array $data): array
    {
        $line    = Message::line($data + ['app' => self::APP]);
        $message = Format::check($line);
        if (($file = getenv('LENS_MESSAGES')) !== false) {
            file_put_contents($file, $line . "\n", FILE_APPEND);
        }

        return $message;
    }

    public function test_a_request_with_everything(): void
    {
        $data = [
            'kind' => 'request', 'time' => 1798740000123, 'trace' => '4bf92f3577b34da6a3ce929d0e0e4736', 'name' => 'GET /orders/{id}',
            'path' => '/orders/7', 'outcome' => 'failed', 'status' => 500, 'ms' => 84.213, 'user' => 42,
            'input' => ['coupon' => 'SPRING', 'card' => '4242 4242 4242 4242'],
            'errors' => [['class' => 'PaymentDeclined', 'message' => 'No card for jane@example.com', 'frames' => [
                ['file' => 'app/Gateway.php', 'line' => 88, 'function' => 'Gateway->charge', 'in_app' => true],
                ['function' => 'array_map', 'file' => null, 'line' => null],
                [],
            ]]],
            'queries'  => [['sql' => 'select * from orders where id = ?', 'n' => 3, 'ms' => 0.42]],
            'timeline' => [
                ['type' => 'query', 'at' => 3.1, 'ms' => 0.42, 'ref' => 0],
                ['type' => 'log', 'at' => 7.5, 'text' => 'warning: password=hunter2'],
                ['type' => 'error', 'at' => 70, 'ref' => 0],
            ],
        ];
        $message = self::make($data);
        self::assertNotSame($message['id'], self::make($data)['id']);
        unset($message['id']);

        self::assertEquals([
            'v' => 1, 'kind' => 'request', 'time' => 1798740000123, 'trace' => '4bf92f3577b34da6a3ce929d0e0e4736', 'app' => self::APP,
            'name' => 'GET /orders/{id}', 'path' => '/orders/7', 'outcome' => 'failed', 'status' => 500, 'ms' => 84.21, 'user' => '42',
            'input' => ['coupon' => 'SPRING', 'card' => '[redacted]'],
            'errors' => [['class' => 'PaymentDeclined', 'message' => 'No card for [email]', 'frames' => [
                ['file' => 'app/Gateway.php', 'line' => 88, 'function' => 'Gateway->charge', 'in_app' => true],
                ['function' => 'array_map'],
                [],
            ]]],
            'queries'  => [['sql' => 'select * from orders where id = ?', 'n' => 3, 'ms' => 0.42]],
            'timeline' => [
                ['type' => 'query', 'at' => 3.1, 'ms' => 0.42, 'ref' => 0],
                ['type' => 'log', 'at' => 7.5, 'text' => 'warning: password=[redacted]'],
                ['type' => 'error', 'at' => 70, 'ref' => 0],
            ],
        ], $message);
    }

    public function test_the_other_kinds(): void
    {
        self::assertSame('ok', self::make(['kind' => 'job', 'name' => 'SendInvoice', 'ms' => 5])['outcome']);
        self::assertSame('failed', self::make(['kind' => 'command', 'name' => 'import', 'errors' => [['class' => 'E']]])['outcome']);
        self::assertSame('ok', self::make(['kind' => 'command', 'name' => 'import', 'errors' => [['class' => 'log.error']]])['outcome']);   // only a line in the log
        self::assertSame('failed', self::make(['kind' => 'command', 'name' => 'import', 'errors' => [['class' => 'E'], ['class' => 'log.error']]])['outcome']);
        self::assertSame(0, self::make(['kind' => 'cron', 'name' => 'backup', 'outcome' => 'skipped', 'ms' => 9])['ms']);
        self::assertSame('ok', self::make(['kind' => 'command', 'name' => 'import', 'outcome' => 'skipped'])['outcome']);
        self::assertSame('ok', self::make(['kind' => 'request', 'name' => 'GET /', 'status' => 404, 'errors' => [['class' => 'E']]])['outcome']);
        self::assertSame('failed', self::make(['kind' => 'request', 'name' => 'GET /', 'status' => 503])['outcome']);
        // The format has no meaning for these on an error.
        self::make(['kind' => 'error', 'errors' => [['class' => 'E']], 'outcome' => 'failed', 'ms' => 3, 'status' => 500]);
    }

    public function test_nothing_to_send(): void
    {
        self::assertNull(Message::line([]));
        self::assertNull(Message::line(['kind' => 'visit', 'name' => 'x', 'app' => self::APP]));
        self::assertNull(Message::line(['kind' => 'error', 'app' => self::APP]));
    }

    /** @return array<string, array{array, array}> what is wrong, and what is still sent */
    public static function mistakes(): array
    {
        $broken = new class {
            public function __toString(): string
            {
                throw new \RuntimeException('broken');
            }
        };
        $error = [['class' => 'E', 'message' => 'boom']];

        return [
            'facts are text'          => [['facts' => 'queue'], ['errors' => $error]],
            'a fact is a list'        => [['facts' => ['queue' => ['a'], 'attempt' => 1]], ['errors' => $error, 'facts' => ['attempt' => 1]]],
            'a fact is no number'     => [['facts' => ['a' => NAN, 'b' => INF, 'c' => 1.5]], ['errors' => $error, 'facts' => ['c' => 1.5]]],
            'a fact has no name'      => [['facts' => ['' => 1]], ['errors' => $error]],
            'too many facts'          => [['facts' => range(1, 21)], ['errors' => $error, 'facts' => range(1, 20)]],
            'input is text'           => [['input' => 'a=1'], ['errors' => $error]],
            'user is an object'       => [['user' => new \stdClass()], ['errors' => $error]],
            'user is a list'          => [['user' => [1]], ['errors' => $error]],
            'name cannot be read'     => [['name' => $broken], ['name' => '(no name)', 'errors' => $error]],
            'one error, not a list'   => [['errors' => $error[0]], ['errors' => $error]],
            'an error is only text'   => [['errors' => 'boom'], ['errors' => [['class' => 'Error', 'message' => 'boom']]]],
            'a message is broken'     => [['errors' => [['class' => 'E', 'message' => $broken]]], ['errors' => [['class' => 'E']]]],
            'frames are text'         => [['errors' => [['class' => 'E', 'message' => 'boom', 'frames' => '#0']]], ['errors' => $error]],
            'a frame is text'         => [['errors' => [['class' => 'E', 'frames' => ['#0']]]], ['errors' => [['class' => 'E', 'frames' => [[]]]]]],
            'a line is text'          => [['errors' => [['class' => 'E', 'frames' => [['file' => 'a', 'line' => 'x']]]]], ['errors' => [['class' => 'E', 'frames' => [['file' => 'a']]]]]],
            'queries are text'        => [['queries' => 'select 1'], ['errors' => $error]],
            'a query is text'         => [['queries' => ['select 1']], ['errors' => $error, 'queries' => [['sql' => '?', 'n' => 1, 'ms' => 0]]]],
            'a step is text'          => [['timeline' => ['x', ['type' => 'log', 'at' => 1]]], ['errors' => $error, 'timeline' => [['type' => 'log', 'at' => 1]]]],
            'status and ms are lists' => [['status' => [], 'ms' => []], ['status' => 500, 'ms' => 0, 'errors' => $error]],
            'app is text'             => [['app' => 'x'], ['app' => ['sdk' => ['name' => 'unknown', 'version' => 'unknown']], 'errors' => $error]],
            'an unknown kind'         => [['kind' => 'visit'], ['kind' => 'error', 'errors' => $error]],
        ];
    }

    #[DataProvider('mistakes')]
    public function test_a_wrong_value_never_costs_the_error(array $wrong, array $sent): void
    {
        $m = self::make($wrong + ['kind' => 'request', 'name' => 'GET /', 'status' => 500, 'errors' => [['class' => 'E', 'message' => 'boom']]]);
        self::assertEquals($sent, array_intersect_key($m, $sent));
        if ($wrong !== ['errors' => ['class' => 'E', 'message' => 'boom']]) {   // nothing was left out of that one
            self::assertTrue($m['details_dropped']);
        }
    }

    public function test_numbers_can_be_text(): void
    {
        $m = self::make(['kind' => 'request', 'name' => 'GET /', 'time' => '1798740000123', 'status' => '404', 'ms' => '12.5',
            'queries' => [['sql' => 'select 1', 'n' => '3', 'ms' => '1.5']], 'timeline' => [['type' => 'query', 'at' => '2', 'ref' => '0']]]);
        self::assertSame([1798740000123, 404, 12.5, 3, 1.5, 2, 0], [$m['time'], $m['status'], $m['ms'], $m['queries'][0]['n'], $m['queries'][0]['ms'], $m['timeline'][0]['at'], $m['timeline'][0]['ref']]);
        self::assertArrayNotHasKey('details_dropped', $m);
    }

    public function test_facts(): void
    {
        $m = self::make(['kind' => 'job', 'name' => 'x', 'facts' => [
            'queue' => 'mails', 'attempt' => 2, 'again' => false, 'nothing' => null, 'empty' => '', 'db_password' => 'hunter2', 'jane@example.com' => 'to jane@example.com', 'a' => '* * * * *',
        ]]);
        self::assertSame(['queue' => 'mails', 'attempt' => 2, 'again' => false, 'db_password' => '[redacted]', '[email]' => 'to [email]', 'a' => '* * * * *'], $m['facts']);
        self::assertArrayNotHasKey('details_dropped', $m);
        self::assertArrayNotHasKey('facts', self::make(['kind' => 'job', 'name' => 'x', 'facts' => ['a' => null]]));
    }

    public function test_long_facts_are_cut(): void
    {
        foreach (['x', '😀', "\xFF"] as $character) {
            $long = str_repeat($character, 20_000);
            $m    = self::make(['kind' => 'job', 'name' => 'x', 'facts' => ['a' => $long, $long => 1]]);
            [$name, $cut] = array_keys($m['facts']);
            self::assertGreaterThan(195, strlen($m['facts'][$name]));
            self::assertGreaterThan(45, strlen($cut));
        }
        // A secret that lies across the cut.
        $m = self::make(['kind' => 'job', 'name' => 'x', 'facts' => ['a' => str_repeat('x ', 95) . 'jane.maria.doe@example.com']]);
        self::assertStringNotContainsString('jane', $m['facts']['a']);
    }

    public function test_release_and_commit(): void
    {
        $commit = str_repeat('0123456789', 4);
        $app    = static fn (array $app): array => array_diff_key(self::make(['kind' => 'job', 'name' => 'x', 'app' => $app + ['sdk' => ['name' => 'a', 'version' => '1']]])['app'], ['sdk' => 0]);
        self::assertSame(['release' => $commit], $app(['commit' => $commit]));
        self::assertSame(['release' => $commit], $app(['commit' => $commit, 'release' => '']));
        self::assertSame(['release' => '1.4.0', 'commit' => $commit], $app(['commit' => $commit, 'release' => '1.4.0']));
        self::assertSame(['release' => $commit], $app(['commit' => str_repeat('a', 64), 'release' => $commit]), 'What was set counts.');
        self::assertSame(['release' => '1.4.0'], $app(['commit' => 'abc1234', 'release' => '1.4.0']));
        self::assertSame([], $app(['commit' => $commit . "\n"]));
    }

    public function test_every_text_a_user_can_reach_is_masked(): void
    {
        $text = 'x jane@example.com';
        $m = self::make(['kind' => 'job', 'name' => $text, 'path' => $text, 'user' => $text, 'input' => [$text => $text], 'errors' => [['class' => 'E', 'message' => $text]],
            'queries' => [['sql' => $text, 'n' => 1]], 'timeline' => [['type' => 'log', 'text' => $text]]]);
        $masked = 'x [email]';
        self::assertSame(array_fill(0, 7, $masked), [$m['name'], $m['path'], $m['user'], $m['input'][$masked], $m['errors'][0]['message'], $m['queries'][0]['sql'], $m['timeline'][0]['text']]);
    }

    /** As much as the format allows is kept: the core's parser must have the same limits. */
    public function test_nothing_is_cut_at_the_limits(): void
    {
        $x = static fn (int $bytes): string => str_repeat('x', $bytes);
        $frame = ['file' => $x(1000), 'line' => 1_000_000_000, 'column' => 1_000_000_000, 'function' => $x(300), 'in_app' => true];
        $data  = [
            'kind' => 'request', 'name' => $x(200), 'path' => $x(1000), 'user' => $x(200), 'status' => 599, 'ms' => 31_536_000_000, 'outcome' => 'ok',
            'facts'    => array_combine(array_map(static fn (int $i): string => $i . $x(48), range(10, 29)), array_fill(0, 20, $x(200))),
            'app'      => ['release' => $x(200), 'commit' => str_repeat('a', 64), 'environment' => $x(100), 'sdk' => ['name' => $x(100), 'version' => $x(100)]],
            'errors'   => [['class' => $x(300), 'message' => $x(2000), 'frames' => array_fill(0, 100, $frame)], ...array_fill(0, 9, ['class' => 'E'])],
            'queries'  => [['sql' => $x(2000), 'n' => 1_000_000_000, 'ms' => 31_536_000_000], ...array_fill(0, 199, ['sql' => 'select 1', 'n' => 1, 'ms' => 0])],
            'timeline' => [['type' => $x(50), 'at' => -31_536_000_000, 'ms' => 31_536_000_000, 'text' => $x(1000)], ...array_fill(0, 499, ['type' => 'query', 'at' => 1, 'ref' => 199])],
        ];
        $m = self::make($data);
        self::assertEquals($data, array_intersect_key($m, $data));
        self::assertArrayNotHasKey('details_dropped', $m);
    }

    public function test_masking_has_a_limit_for_each_message(): void
    {
        $m = self::make(['kind' => 'job', 'name' => 'x', 'errors' => [['class' => 'E', 'message' => 'boom']],
            'queries'  => array_fill(0, 200, ['sql' => str_repeat('x', 2000), 'n' => 1]),
            'timeline' => [['type' => 'query', 'ref' => 0], ...array_map(static fn (int $i): array => ['type' => 'log', 'at' => $i, 'text' => str_repeat('x', 1000)], range(1, 400)),
                ['type' => 'query', 'ref' => 199], ['type' => 'error', 'ref' => 0]]]);

        self::assertSame(['?', 2000], [$m['queries'][0]['sql'], strlen($m['queries'][199]['sql'])], 'The latest statements are kept.');
        self::assertCount(200, $m['queries']);
        self::assertSame(['query', 'error'], array_column(array_slice($m['timeline'], -2), 'type'));
        self::assertSame(400, $m['timeline'][count($m['timeline']) - 3]['at']);
        self::assertCount(66 + 3, $m['timeline']);
        self::assertTrue($m['details_dropped']);
    }

    public function test_the_query_string_is_never_sent(): void
    {
        self::assertSame('/orders/7', self::make(['kind' => 'request', 'name' => 'GET /orders/{id}', 'path' => '/orders/7?code=abc#x'])['path']);
    }

    public function test_everything_too_long_is_cut(): void
    {
        foreach (['x', 'é', '漢', '😀', "\xFF", "\x01", '"'] as $character) {
            $long  = str_repeat($character, 20_000);
            $error = ['class' => $long, 'message' => $long, 'frames' => array_fill(0, 150, ['file' => $long, 'function' => $long, 'line' => PHP_INT_MAX, 'column' => -5])];
            $m     = self::make([
                'kind' => 'request', 'name' => $long, 'path' => $long, 'user' => $long, 'status' => 9000, 'ms' => INF, 'time' => 1798740000,
                'trace' => $long, 'outcome' => $long, 'input' => ['a' => $long, $long => $long],
                'app' => ['release' => $long, 'environment' => $long, 'sdk' => ['name' => $long, 'version' => $long]],
                'errors' => array_fill(0, 12, $error),
                'queries' => array_fill(0, 250, ['sql' => $long, 'n' => 0, 'ms' => NAN]),
                'timeline' => array_fill(0, 600, ['type' => $long, 'text' => $long, 'at' => -INF, 'ms' => -1]),
            ]);
            self::assertTrue($m['details_dropped']);
            self::assertGreaterThan(190, strlen($m['name']));
        }
    }

    public function test_details_are_dropped_in_order(): void
    {
        $long   = str_repeat("\x01", 1000);   // 6 times as long in JSON
        $frames = fn (int $n): array => ['class' => 'E', 'frames' => array_fill(0, $n, ['file' => $long])];
        $make   = fn (array $errors, int $queries, int $steps): array => self::make([
            'kind' => 'job', 'name' => 'x', 'input' => ['a' => 1], 'errors' => $errors,
            'queries' => array_fill(0, $queries, ['sql' => $long, 'n' => 1]), 'timeline' => array_fill(0, $steps, ['type' => 'log', 'text' => $long]),
        ]);
        $left = static fn (array $m): array => array_values(array_intersect(['timeline', 'queries', 'input', 'errors', 'details_dropped'], array_keys($m)));

        self::assertSame(['timeline', 'queries', 'input', 'errors'], $left($make([$frames(1)], 10, 10)));
        self::assertSame(['queries', 'input', 'errors', 'details_dropped'], $left($make([$frames(80)], 60, 60)));
        self::assertSame(['input', 'errors', 'details_dropped'], $left($make([$frames(100), $frames(20)], 100, 10)));
        $m = $make([$frames(100), $frames(100)], 1, 1);
        self::assertSame(['errors', 'details_dropped'], $left($m));
        self::assertCount(1, $m['errors']);
        self::assertTrue(self::make(['kind' => 'error', 'errors' => [$frames(100), $frames(100)]])['details_dropped']);
    }

    public function test_the_latest_steps_are_kept_and_point_to_the_right_query(): void
    {
        $queries = $steps = [];
        for ($i = 0; $i < 250; $i++) {
            $queries[] = ['sql' => "select {$i}", 'n' => 1];
            array_push($steps, ['type' => 'query', 'at' => $i, 'ref' => $i], ['type' => 'log', 'at' => $i, 'text' => "log {$i}"]);
        }
        $steps[] = ['type' => 'error', 'at' => 250, 'ref' => 0];
        $m = self::make(['kind' => 'job', 'name' => 'x', 'errors' => [['class' => 'E']], 'queries' => $queries, 'timeline' => $steps]);

        self::assertCount(200, $m['queries']);
        self::assertSame(['type' => 'error', 'at' => 250, 'ref' => 0], end($m['timeline']));
        self::assertCount(450, array_slice($m['timeline'], 0, -1));
        foreach ($m['timeline'] as $step) {
            if ($step['type'] === 'query') {
                self::assertSame("select {$step['at']}", $m['queries'][$step['ref']]['sql']);
            }
        }
        self::assertTrue($m['details_dropped']);
    }

    public function test_steps_point_only_to_what_is_sent(): void
    {
        $m = self::make([
            'kind' => 'job', 'name' => 'x', 'errors' => [['class' => '']], 'queries' => [['sql' => '', 'n' => 1]],
            'timeline' => [['type' => 'query', 'ref' => 0], ['type' => 'query', 'ref' => 1], ['type' => 'query'], ['type' => 'error', 'ref' => 1], ['type' => '']],
        ]);
        self::assertCount(1, $m['timeline']);
        self::assertTrue($m['details_dropped']);
    }

    public function test_input_is_an_object_with_every_name_once(): void
    {
        $make = static fn (array $input): array => self::make(['kind' => 'job', 'name' => 'x', 'input' => $input]);

        self::assertArrayNotHasKey('input', $make([]));
        self::assertSame(['a', 'b'], $make(['a', 'b'])['input']);
        self::assertCount(1, $make(["\xFF" => 1, "\xFE" => 2, "\u{FFFD}" => 3])['input']);
        self::assertCount(1, $make(['a@example.com' => 1, 'b@example.com' => 2])['input']);
        $make(['a' => ["\0b" => NAN, '' => INF, 'c' => STDIN, 'd' => []]]);
        $make(array_fill(0, 5000, "\x01"));
        $make(array_fill(0, 5000, PHP_INT_MIN));
        $make(array_fill(0, 5000, [-1.2345678901234567e-300]));
        $deep = [];
        $deep['again'] = &$deep;
        $make($deep);
    }

    public function test_random_bytes(): void
    {
        $text = static fn (): string => random_bytes(random_int(1, 3000));
        for ($i = 0; $i < 200; $i++) {
            self::make([
                'kind' => ['request', 'job', 'command', 'cron', 'error'][$i % 5], 'name' => 'x' . $text(), 'path' => $text(), 'user' => $text(),
                'input' => [$text() => $text(), 'list' => [$text(), [$text() => $text()]]],
                'errors' => [['class' => $text(), 'message' => $text(), 'frames' => [['file' => $text(), 'function' => $text()]]]],
                'queries' => [['sql' => $text(), 'n' => random_int(0, PHP_INT_MAX)]], 'timeline' => [['type' => $text(), 'text' => $text()], ['type' => 'query', 'ref' => 0]],
            ]);
        }
    }

    public function test_text_that_cannot_be_masked_is_not_sent(): void
    {
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1');
        try {
            $line = (string) Message::line(['kind' => 'error', 'app' => self::APP, 'path' => '/a?b=secret-one', 'input' => ['note' => 'password=secret-two'],
                'errors' => [['class' => 'E', 'message' => 'password=secret-three']]]);
        } finally {
            ini_restore('pcre.jit');
            ini_restore('pcre.backtrack_limit');
        }
        self::assertStringNotContainsString('secret-', $line);
        self::assertStringContainsString(Mask::FAILED, $line);
    }

    public function test_what_the_caller_says_about_the_list_of_errors(): void
    {
        $line = Message::line(['kind' => 'error', 'app' => ['sdk' => ['name' => 'a', 'version' => '1']], 'details_dropped' => true,
            'errors' => [['class' => 'A', 'cause' => true], ['class' => 'B', 'cause' => true], ['class' => 'C', 'cause' => 'yes']]]);
        $m = Format::check($line);
        self::assertTrue($m['details_dropped']);
        self::assertSame([['class' => 'A'], ['class' => 'B', 'cause' => true], ['class' => 'C']], $m['errors']);
    }

    public function test_secrets_in_code_are_masked_and_its_lines_keep_their_numbers(): void
    {
        $code = "\$a = 1;\n\$options = ['password' => [\n    'hunter22',\n]];\n\$key = 'AKIAABCDEFGHIJKLMNOP';\nthrow new E;";
        $read = static fn (array $frame): array => Format::check(Message::line(['kind' => 'error', 'app' => ['sdk' => ['name' => 'a', 'version' => '1']], 'errors' => [['class' => 'E', 'frames' => [$frame]]]]))['errors'][0]['frames'][0];
        $kept = $read(['file' => 'a.php', 'line' => 12, 'code' => $code, 'code_from' => 7]);
        self::assertSame(7, $kept['code_from']);
        self::assertSame('throw new E;', explode("\n", $kept['code'])[5]);
        self::assertStringNotContainsString('AKIAABCDEFGHIJKLMNOP', $kept['code']);
        self::assertStringNotContainsString('hunter22', $kept['code']);
        self::assertSame(['file' => 'a.php'], $read(['file' => 'a.php', 'code' => "\n ", 'code_from' => 7]));
        self::assertSame(4000, strlen($read(['code' => str_repeat("line\n", 2000), 'code_from' => 1])['code']));
    }
}
