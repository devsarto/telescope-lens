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
            'headers as JSON'     => ['{"authorization":["Token abc123"],"a":1}', '{"authorization":[redacted],"a":1}'],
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
            'list in a form'      => ['password[]=hunter2&a=1', 'password[]=[redacted]&a=1'],
            'place in a list'     => ['password[0]=hunter2&password["a"]=hunter3', 'password[0]=[redacted]&password["a"]=[redacted]'],
            'bracket in quotes'   => ['{"password":{"a":"x}hun\"ter2"}},"ok":1}', '{"password":[redacted]},"ok":1}'],
            'inside a secret'     => ['{"password":{"a":{"b":"x"},"c":["y"]},"ok":1}', '{"password":[redacted],"ok":1}'],
            'name and value'      => ['{"name":"password","value":"two words"}', '{"name":"password","value":"[redacted]"}'],
            'option'              => ['mysqldump --password hunter2 --db-token  abc123 shop', 'mysqldump --password [redacted] --db-token  [redacted] shop'],
            'option in quotes'    => ['run --api-key "two words" --smtp-pass \'it is\' now', 'run --api-key "[redacted]" --smtp-pass \'[redacted]\' now'],
            'one-time code'       => ['otp: 482913', 'otp: [redacted]'],
            'URL'                 => ['mysql://root:s3cret!@localhost:3306/app', 'mysql://root:[redacted]@localhost:3306/app'],
            'Stripe'              => ['using sk_live_abcdefghijklmnop1234 today', 'using [key] today'],
            'AWS'                 => ['key AKIAIOSFODNN7EXAMPLE leaked', 'key [key] leaked'],
            'GitHub'              => ['ghp_abcdefghijklmnopqrstuvwxyz0123 pushed', '[key] pushed'],
            'Slack'               => ['with xoxb-1234567890-abcdef to', 'with [key] to'],
            'GitLab'              => ['with glpat-abcdefghij0123456789 to', 'with [key] to'],
            'Google'              => ['with AIzaSyA-abcdefghijklmnopqrstuvwxyz_0 to', 'with [key] to'],
            'SendGrid'            => ['with SG.abcdefghijkl.mnopqrstuvwxyz to', 'with [key] to'],
            'npm'                 => ['with npm_abcdefghijklmnopqrstuvwxyz to', 'with [key] to'],
            'Slack hook'          => ['POST https://hooks.slack.com/services/T0/B0/xyz 404', 'POST https://hooks.slack.com/[redacted] 404'],
            'Discord hook'        => ['POST https://discord.com/api/v10/webhooks/123456789012345678/aB-c_d 404', 'POST https://discord.com/api/v10/webhooks/[redacted] 404'],
            'Telegram'            => ['GET https://api.telegram.org/bot123456789:AAHdqTcvCH1vGWJxfSeofSAs0K5PALDsaw/getMe', 'GET https://api.telegram.org/[key]/getMe'],
            'private key'         => ["key {$key} end", 'key [key] end'],
            'JWT'                 => ['got eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.dozjgNryP4J3 ok', 'got [jwt] ok'],
            'hash'                => ['id da39a3ee5e6b4b0d3255bfef95601890afd80709 expired', 'id [hex] expired'],
            'random token'        => ['/invite/Zk3j9xQp2LmN8vB5cR7tY1aWq0Es4Dfg/accept', '/invite/[redacted]/accept'],
            'argument'            => ["define('DB_PASSWORD', 'hunter2 \\'x'); env( \"API_KEY\" , \"abc\" )", "define('DB_PASSWORD', '[redacted]'); env( \"API_KEY\" , \"[redacted]\" )"],
            'setting by its path' => ["config()->set('services.x.secret', 'hunter2')", "config()->set('services.x.secret', '[redacted]')"],
            'token of a client'   => ["Http::withToken('hunter2')->setApiKey( 'a b')", "Http::withToken('[redacted]')->setApiKey( '[redacted]')"],
            'basic login'         => ["withBasicAuth('joe', 'hunter2') withBasicAuth(\$user, 'hunter2')", "withBasicAuth('joe', '[redacted]') withBasicAuth(\$user, '[redacted]')"],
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
            'select * from "sessions" inner join "users" on "sessions"."token" = "users"."token"',
            'App\\Exceptions\\InvalidPasswordException: wrong for user 7',
            'select * from a inner join b on a.token = b.token where a.id = ?', 'on a.api_token = b.api_token',
            'max_tokens: 4096 is too high', '{"name":"city","value":"Berlin"}',
            'Undefined property: App\\Models\\User::$token',
            'bypass=always', 'compass: north', 'tokens=512', 'unexpected token "catch"', 'token === null',
            'Target class [App\\Http\\Controllers\\VeryLongNamedAdministrationOrdersController] does not exist.',
            'order 4242 4242 4242 4241', '',
            'Http::withToken($token)->withBasicAuth($user, $password)', "env('DB_PASSWORD', '')", "env('APP_NAME', 'Shop')",
            "trans('passwords.user', 'de')", "\$table->string('token', 64)", "\$request->cookie('language')",
            'run --password --force', 'run --password -v', 'run --no-interaction shop --passes three', 'a password -- the new one',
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

    /** The same names count in input and in text. */
    public function test_names_of_secrets(): void
    {
        $secret = ['password', 'Password', 'PASSWORD', 'db_password', 'dbpassword', 'newPassword', 'password_confirmation', 'passwordConfirmation', 'password2', 'passwd',
            'pwd', 'pass', 'userPass', 'newPass', 'smtp_pass', 'SMTP_PASS', 'passphrase', 'pass_code', 'pin', 'userPin', 'pin_code', 'pinCode', 'PINCode', 'otp', 'loginOtp', 'otp_code',
            'cvv', 'cvv2', 'cardCvc', 'userIban', 'ssn', 'security_code', 'securityCode', 'creditCard', 'credit_card', 'card', 'cardNumber', 'card-number',
            'token', '_token', 'tokens', 'accessToken', 'access_token', 'accesstoken', 'token_hash', 'jwt', 'secret', 'client_secret', 'secret_key', 'secretAnswer', 'credentials',
            'api_key', 'apiKey', 'apikey', 'API_KEY', 'APIKey', 'x-api-key', 'app_key', 'APP_KEY', 'private_key', 'access_key', 'signature', 'session_id', 'sessionId',
            'PHPSESSID', 'laravel_session', 'userSession', 'authorization', 'cookie',
            'passkey', 'card_num', 'card_no', 'encryption_key', 'signing_key', 'token_value'];
        $ordinary = ['compass', 'bypass', 'passenger', 'passed', 'shipping', 'spin', 'pinned', 'PINNED', 'opinion', 'monkey', 'key', 'keyboard', 'public_key', 'author', 'authors',
            'secretary', 'discard', 'cardinal', 'card_type', 'cardNotes', 'token_type', 'tokenizer', 'tokens_used', 'session', 'sessions', 'name', 'happyKey', 'adoption'];

        foreach (['secret' => $secret, 'ordinary' => $ordinary] as $kind => $names) {
            foreach ($names as $name) {
                $value = $kind === 'secret' ? '[redacted]' : 'a value';
                self::assertSame([$name => $value], Mask::input([$name => 'a value'], 1000), $name);
                self::assertSame("{\"{$name}\":\"{$value}\"}", str_replace('":[redacted]', '":"[redacted]"', Mask::text("{\"{$name}\":\"a value\"}", 1000)), $name);
                self::assertSame("{$name}=" . ($kind === 'secret' ? '[redacted]' : 'abcd'), Mask::text("{$name}=abcd", 1000), $name);
            }
        }
        self::assertSame(['max_tokens' => 4096, 'a' => ['name' => 'password', 'value' => '[redacted]'], 'b' => ['name' => 'city', 'value' => 'Berlin']],
            Mask::input(['max_tokens' => 4096, 'a' => ['name' => 'password', 'value' => 'x'], 'b' => ['name' => 'city', 'value' => 'Berlin']], 1000));
        self::assertSame(['[redacted]'], array_values(Mask::input([str_repeat('a', 8_000_000) => 'x'], 1000)));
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

    public function test_options_of_one_letter(): void
    {
        foreach ([
            'mysqldump -u root -pS3cret shop'       => 'mysqldump -u root -p[redacted] shop',
            "mysql -uroot -psecret -e 'select 1'"   => "mysql -uroot -p[redacted] -e 'select 1'",
            "'mariadb-dump' '-psecret' 'shop'"      => "'mariadb-dump' '-p[redacted]' 'shop'",
            "7z a -p'two words' a.7z"               => "7z a -p'[redacted]' a.7z",
            'Scheduled command [mysqldump -pS3cret] failed with exit code [2].' => 'Scheduled command [mysqldump -p[redacted]] failed with exit code [2].',
            'curl -u admin:pw https://a.example/'   => 'curl -u admin:[redacted] https://a.example/',
            "'curl' '-u' 'admin:S3cret'"            => "'curl' '-u' 'admin:[redacted]'",
            "curl -uadmin:pw --user='admin:pw'"     => "curl -uadmin:[redacted] --user='admin:[redacted]'",
        ] as $line => $masked) {
            self::assertSame($masked, Mask::text($line, 200));
            self::assertSame($masked, Mask::name($line, 200));
        }
        foreach (['mysql -u root -p shop', 'ssh -p 80 host', 'ssh -p2222 host', 'docker run -u 1000:1000 -p8080:80 -p127.0.0.1:81:81 shop', 'find . -path ./vendor -print',
            'ffmpeg -pix_fmt yuv420p -profile:v main', 'php artisan serve -p=8080', 'tar -p./here', 'curl -u admin https://a.example:80/', 'half-pS3cret'] as $line) {
            self::assertSame($line, Mask::text($line, 200));
        }
    }

    public function test_the_name_of_a_command_keeps_its_colon(): void
    {
        foreach (['password:reset', 'password:expire', 'jwt:secret', 'token:prune', 'app:token:prune-old', "'artisan' password:reset --force", 'GET /password/{token}'] as $name) {
            self::assertSame($name, Mask::name($name, 200));
        }
        self::assertSame('backup:run --password=[redacted] token:prune', Mask::name('backup:run --password=x1y2 token:prune', 200));
        self::assertSame('password:reset --token [redacted] password:[redacted]', Mask::name('password:reset --token ' . str_repeat('aB3', 12) . ' password:hunter2', 200));
        self::assertSame('curl https://bob:[redacted]@localhost/ [email]', Mask::name('curl https://bob:abc@localhost/ jane@example.com', 200));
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

    public function test_what_is_masked_in_code_leaves_its_lines(): void
    {
        $body = implode("\n", array_map(static fn (int $i): string => substr(base64_encode(hash('sha512', "line {$i}", true)), 0, 64), range(1, 25))) . "\n5cam7DY+vrKq9VfNJKeJwQ==";
        $key  = "-----BEGIN RSA PRIVATE KEY-----\n{$body}\n-----END RSA PRIVATE KEY-----";
        $code = "<?php\n\$a = ['credentials' => [\n    'bob',\n    'hunter2-Long',\n]];\n\$key = '{$key}';\nthrow new E;";
        $kept = Mask::code($code, 4000);
        self::assertSame("<?php\n\$a = ['credentials' => [redacted]\n\n\n];\n\$key = '[key]" . str_repeat("\n", 27) . "';\nthrow new E;", $kept);

        $lines = explode("\n", $code);
        foreach ([8, 20, 31] as $from) {   // the key begins above these lines
            $part = Mask::code(implode("\n", array_slice($lines, $from)), 4000);
            self::assertCount(count($lines) - $from, explode("\n", $part));
            self::assertStringEndsWith("';\nthrow new E;", $part);
            self::assertDoesNotMatchRegularExpression('/[\w+\/=]{20}/', $part);
        }
        $middle = Mask::code(implode("\n", array_slice($lines, 10, 15)), 4000);   // and ends below them
        self::assertSame(implode("\n", array_fill(0, 15, '[key]')), $middle);

        $joined = implode("\n", array_map(static fn (string $line): string => "    . \"{$line}\\n\"", array_slice($lines, 10, 15)));
        self::assertDoesNotMatchRegularExpression('/[\w+\/=]{20}/', Mask::code($joined, 4000));

        $plain = "use App\\Models\\Order;\n// ----- a line -----\n\$total = \$order->lines()->sum('price');\n\n";
        self::assertSame($plain, Mask::code($plain, 4000));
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
        $parts = ['--', '--a-', '--password ', '--password "', '--a', '{"', '{\\"', '"\\', 'password{"', 'password[0]', 'password[a', 'password=a.', '{', '[', '}', 'password{', 'password:{', 'password[', 'name', '"name":"a', '"name":"password","value', 'passwordA', 'pin-', 'mysql ', '-p', ' -pa-', '-u', '-u a', '-u a:',
            'a', '1', 'A1', 'a.', 'a@', 'a@a.', 'a%40', '1 ', '1-', '4242 ', '_a', 'sk_', 'sk-a', 'eyJ', 'eyJaaaaaaaa.', '://', '://a:', 'Bearer ',
            'password', 'password ', 'password=', 'password="', "password='", 'password\\', 'password=\\"', 'password"\'`]', 'token:', 'token::',
            '(', '( ', "('", "('password'", "('password', '", "('a.", "withToken('", 'with', 'witha', "withBasicAuth('", 'withBasicAuth(a', 'withBasicAuth( ',
            '"', '\\', '\\"', ' ', "\n", '-', '-----', '-----BEGIN PRIVATE KEY-----', '-----BEGIN ', 'cookie', 'cookie: ', 'f', 'aB3', "\xC3\xA9", "\xFF"];

        return array_combine($parts, array_map(static fn (string $part): array => [$part], $parts));
    }

    /** With 8 times the text, time that grows in proportion is 8 times as long, and with the square 64 times. */
    #[DataProvider('hostile')]
    public function test_hostile_text_takes_time_in_proportion(string $part): void
    {
        $time = static function (int $bytes) use ($part): float {
            $text = 'x ' . str_repeat($part, intdiv($bytes, strlen($part))) . '!';
            $best = INF;   // the best of a few: other work on the machine only makes it longer
            for ($i = 0; $i < 5; $i++) {
                $start = hrtime(true);
                Mask::text($text, $bytes + 10);
                Mask::code($text, $bytes + 10);
                $best = min($best, (hrtime(true) - $start) / 1e6);
            }

            return $best;
        };

        self::assertLessThan(24 * $time(50_000) + 5, $time(400_000));
    }
}
