<?php

namespace Lens\Tests;

use Lens\Mask;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MaskTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function secrets(): array
    {
        $key = "-----BEGIN RSA PRIVATE KEY-----\nProc-Type: 4,ENCRYPTED\nMIIEow/abc+123==\n-----END RSA PRIVATE KEY-----";

        return [
            'e-mail'              => ['sent to jane.doe+test@corp.example.co.uk.', 'sent to [email].'],
            'e-mail, not English' => ['para jané@exämple.com ok', 'para [email] ok'],
            'e-mail in a URL'     => ['/users/jane%40example.com/edit', '/users/[email]/edit'],
            'bearer'              => ['sent Bearer abcDEF123456789.xyz to it', 'sent Bearer [redacted] to it'],
            'header'              => ["Authorization: Digest username=\"bob\"\nHost: a", "Authorization: [redacted]\"bob\"\nHost: a"],
            'cookies'             => ["Cookie: a=1; lens_session=abc def\nHost: a", "Cookie: [redacted]\nHost: a"],
            'headers as JSON'     => ['{"authorization":["Token abc123"],"a":1}', '{"authorization":["[redacted]"],"a":1}'],
            'password'            => ['login failed password=hunter2secret for admin', 'login failed password=[redacted] for admin'],
            'confirmation'        => ['password_confirmation=hunter2&a=1', 'password_confirmation=[redacted]&a=1'],
            'JSON'                => ['{"api_key": "9f8e7d6c5b4a", "ok": true}', '{"api_key": "[redacted]", "ok": true}'],
            'spaces in quotes'    => ['{"password":"my dog\'s \"name\"","ok":1}', '{"password":"[redacted]","ok":1}'],
            'JSON in JSON'        => ['{\"password\":\"two words\",\"ok\":1}', '{\"password\":\"[redacted]\",\"ok\":1}'],
            'PHP array'           => ["['password' => 'hunter2', 'a' => 1]", "['password' => '[redacted]', 'a' => 1]"],
            'print_r'             => ['[password] => hunter2', '[password] => [redacted]'],
            'form field'          => ['user[password]=hunter2&a=1', 'user[password]=[redacted]&a=1'],
            'XML'                 => ['<password>hunter2</password>', '<password>[redacted]</password>'],
            'closing quote cut'   => ['{"password":"my secret wor', '{"password":"[redacted]'],
            'setting'             => ['DB_PASSWORD=hunter2 is wrong', 'DB_PASSWORD=[redacted] is wrong'],
            'camel case'          => ['{"accessToken":"abc123def"}', '{"accessToken":"[redacted]"}'],
            'own header'          => ['x-api-key: 9f8e7d6c', 'x-api-key: [redacted]'],
            'SQL'                 => ["set `remember_token` = 'abc 123' where id = 1", "set `remember_token` = '[redacted]' where id = 1"],
            'pass'                => ['smtp_pass=hunter2 failed', 'smtp_pass=[redacted] failed'],
            'one-time code'       => ['otp: 482913', 'otp: [redacted]'],
            'URL'                 => ['mysql://root:s3cret!@localhost:3306/app', 'mysql://root:[redacted]@localhost:3306/app'],
            'Stripe'              => ['using sk_live_abcdefghijklmnop1234 today', 'using [key] today'],
            'AWS'                 => ['key AKIAIOSFODNN7EXAMPLE leaked', 'key [key] leaked'],
            'GitHub'              => ['ghp_abcdefghijklmnopqrstuvwxyz0123 pushed', '[key] pushed'],
            'Slack hook'          => ['POST https://hooks.slack.com/services/T0/B0/xyz 404', 'POST https://hooks.slack.com/[redacted] 404'],
            'private key'         => ["key {$key} end", 'key [key] end'],
            'JWT'                 => ['got eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.dozjgNryP4J3 ok', 'got [jwt] ok'],
            'hash'                => ['id da39a3ee5e6b4b0d3255bfef95601890afd80709 expired', 'id [hex] expired'],
            'random token'        => ['/invite/Zk3j9xQp2LmN8vB5cR7tY1aWq0Es4Dfg/accept', '/invite/[redacted]/accept'],
            'card'                => ['card 4242 4242 4242 4242 declined', 'card [card] declined'],
            'card after a number' => ['order 12 4242-4242-4242-4242', 'order 12 [card]'],
            'card, no spaces'     => ['card 378282246310005', 'card [card]'],
        ];
    }

    #[DataProvider('secrets')]
    public function test_a_secret_is_masked(string $text, string $masked): void
    {
        self::assertSame($masked, Mask::text($text, 2000));
        self::assertSame($masked, Mask::text($masked, 2000), 'Masking twice must change nothing.');
    }

    /** @return list<array{string}> */
    public static function ordinary(): array
    {
        return array_map(static fn (string $text): array => [$text], [
            "select * from `orders` where `user_id` = 42 and `created_at` > '2026-01-01 10:00:00' limit 10",
            'select * from users where password = ? and token = $1',
            'ts=1767261600000 batch=9c8e2b1a-7f3d-4c5e-9a1b-2d3e4f5a6b7c',
            'App\\Services\\TokenService@refresh at app/Services/TokenService.php:88',
            'Call to undefined method App\\Auth\\Password::brokerFor()',
            "Access denied for user 'root'@'localhost' (using password: YES)",
            'Undefined property: App\\Models\\User::$token',
            'bypass=always', 'compass: north', 'tokens=512', 'unexpected token "catch"', 'token === null',
            'Target class [App\\Http\\Controllers\\VeryLongNamedAdministrationOrdersController] does not exist.',
            'order 4242 4242 4242 4241', '',
        ]);
    }

    #[DataProvider('ordinary')]
    public function test_ordinary_text_stays(string $text): void
    {
        self::assertSame($text, Mask::text($text, 2000));
    }

    public function test_a_secret_across_the_cut_is_masked(): void
    {
        foreach (self::secrets() as $name => [$text]) {
            $text  = str_repeat('.', 150) . ' ' . $text . str_repeat(' .', 1000);
            $whole = Mask::text($text, 10_000);
            for ($limit = 150; $limit <= 300; $limit++) {
                self::assertStringStartsWith(Mask::text($text, $limit), $whole, $name);
            }
        }
        // Masking what comes first makes room for what comes last: half an address must not move into it.
        $text = str_repeat('password=' . str_repeat('x', 200) . ' ', 3) . str_repeat('. ', 119) . 'jane.doe@example.com';
        self::assertStringNotContainsString('jane', Mask::text($text, 598));
        // One secret longer than all that is looked at.
        self::assertSame('GET /[jwt]', Mask::text('GET /eyJ' . str_repeat('a', 1000) . '.b', 200));
        self::assertSame('[cut]', Mask::text('eyJ' . str_repeat('a', 100_000), 200));
    }

    public function test_input_is_masked_by_the_name_of_its_key(): void
    {
        self::assertSame([
            'password' => '[redacted]', 'password_confirmation' => '[redacted]', 'Authorization' => '[redacted]',
            'db_password' => '[redacted]', '_token' => '[redacted]', 'has_token' => true, 'secret' => ['a' => '[redacted]', 'b' => null],
            'old_password' => '********', 'client_secret' => '[redacted]', 'cardNumber' => '[redacted]', 'cvv' => '[redacted]',
            'compass' => 'north', 'shipping' => 'fast', 'tokens_used' => 42, 'token' => null, 'number' => '[card]',
            'nested' => ['api_key' => '[redacted]', 'note' => 'to [email]', 'price' => 1.5], 'file' => 'stdClass',
            '[email]' => 1, 0 => 'list',
        ], Mask::input([
            'password' => 'plain words', 'password_confirmation' => 'plain words', 'Authorization' => 'abc',
            'db_password' => 12345, '_token' => 'abc', 'has_token' => true, 'secret' => ['a' => 'x', 'b' => null],
            'old_password' => '********', 'client_secret' => new \stdClass(), 'cardNumber' => '1', 'cvv' => 123,
            'compass' => 'north', 'shipping' => 'fast', 'tokens_used' => 42, 'token' => null, 'number' => 4242424242424242,
            'nested' => ['api_key' => 'k', 'note' => 'to ada@example.com', 'price' => 1.5], 'file' => new \stdClass(),
            'ada@example.com' => 1, 0 => 'list',
        ], 10_000));
    }

    public function test_input_is_cut(): void
    {
        $deep = [];
        $deep['again'] = &$deep;
        self::assertStringContainsString('[cut]', json_encode(Mask::input($deep, 10_000)));

        self::assertSame(1000, strlen(Mask::input(['text' => str_repeat('x', 5_000_000)], 10_000)['text']));

        $many = Mask::input(range(1, 1_000_000), 1000);
        self::assertLessThan(100, count($many));
        self::assertSame('[cut]', $many['…']);
    }

    public function test_text_that_cannot_be_masked_is_not_sent(): void
    {
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1');
        try {
            self::assertSame(Mask::FAILED, Mask::text('another password=hunter2 for jane@example.com', 2000));
        } finally {
            ini_restore('pcre.jit');
            ini_restore('pcre.backtrack_limit');
        }
    }

    /** @return array<string, array{string}> */
    public static function hostile(): array
    {
        $parts = ['a', '1', 'A1', 'a.', 'a@', 'a@a.', 'a%40', '1 ', '1-', '4242 ', '_a', 'sk_', 'sk-a', 'eyJ', 'eyJaaaaaaaa.', '://', '://a:', 'Bearer ',
            'password', 'password ', 'password=', 'password="', "password='", 'password\\', 'password=\\"', 'password"\'`]', 'token:', 'token::',
            '"', '\\', '\\"', ' ', "\n", '-', '-----', '-----BEGIN PRIVATE KEY-----', '-----BEGIN ', 'cookie', 'cookie: ', 'f', 'aB3', "\xC3\xA9", "\xFF"];

        return array_combine($parts, array_map(static fn (string $part): array => [$part], $parts));
    }

    /** Four times the text may take about four times as long; sixteen would mean it grows with the square. */
    #[DataProvider('hostile')]
    public function test_hostile_text_takes_time_in_proportion(string $part): void
    {
        $time = static function (int $bytes) use ($part): float {
            $text = 'x ' . str_repeat($part, intdiv($bytes, strlen($part))) . '!';
            $best = INF;
            for ($i = 0; $i < 3; $i++) {
                $start = hrtime(true);
                Mask::text($text, $bytes + 10);
                $best = min($best, (hrtime(true) - $start) / 1e6);
            }

            return $best;
        };

        self::assertLessThan(8 * $time(50_000) + 2, $time(200_000));
        self::assertLessThan(5, $time(2000), 'As long as an error message can be.');
    }
}
