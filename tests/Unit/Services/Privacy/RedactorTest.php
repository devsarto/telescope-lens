<?php

use DevSarto\TelescopeLens\Services\Privacy\Redactor;

it('masks the common secret shapes', function (string $input, string $mustNotContain, string $mustContain) {
    $out = (new Redactor())->redact($input);

    expect($out)->not->toContain($mustNotContain);
    expect($out)->toContain($mustContain);
})->with([
    'email'          => ['mail sent to jane.doe+test@corp.example.co.uk ok', 'jane.doe', '[email]'],
    'bearer token'   => ['Authorization: Bearer abcDEF123456789.xyz', 'abcDEF123456789', 'Bearer [redacted]'],
    'password pair'  => ['login failed password=hunter2secret for admin', 'hunter2secret', 'password=[redacted]'],
    'json token'     => ['{"api_key": "9f8e7d6c5b4a", "ok": true}', '9f8e7d6c5b4a', '[redacted]'],
    'stripe key'     => ['using sk_live_abcdefghijklmnop1234 today', 'abcdefghijklmnop', '[key]'],
    'aws key'        => ['key AKIAIOSFODNN7EXAMPLE leaked', 'AKIAIOSFODNN7EXAMPLE', '[key]'],
    'github token'   => ['ghp_abcdefghijklmnopqrstuvwxyz0123 pushed', 'ghp_abcdefghij', '[key]'],
    'jwt'            => ['cookie eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.dozjgNryP4J3jVmNHl0w5N_XgL0n3I9P', 'eyJhbGciOi', '[jwt]'],
    'sha1 hash'      => ['session da39a3ee5e6b4b0d3255bfef95601890afd80709 expired', 'da39a3ee5e6b', '[hex]'],
    'card number'    => ['card 4242 4242 4242 4242 declined', '4242 4242', '[card]'],
]);

it('leaves ordinary telemetry readable', function () {
    $redactor = new Redactor();

    $sql = "select * from `orders` where `user_id` = 42 and `created_at` > '2026-01-01 10:00:00' limit 10";
    expect($redactor->redact($sql))->toBe($sql);

    // A 13-digit millisecond timestamp and a UUID are not secrets.
    expect($redactor->redact('ts=1767261600000 batch=9c8e2b1a-7f3d-4c5e-9a1b-2d3e4f5a6b7c'))
        ->toBe('ts=1767261600000 batch=9c8e2b1a-7f3d-4c5e-9a1b-2d3e4f5a6b7c');

    expect($redactor->redact('App\\Services\\TokenService@refresh at app/Services/TokenService.php:88'))
        ->toBe('App\\Services\\TokenService@refresh at app/Services/TokenService.php:88');
});

it('applies custom patterns and survives a broken one', function () {
    config()->set('telescope-lens.privacy.redact_patterns', ['/acct_[a-z0-9]+/', '/(unclosed']);

    expect((new Redactor())->redact('charge on acct_9x8y7z failed'))->toBe('charge on [redacted] failed');
});

it('does nothing when redaction is switched off', function () {
    config()->set('telescope-lens.privacy.redact', false);

    expect((new Redactor())->redact('to ada@example.com'))->toBe('to ada@example.com');
});

it('redacts strings inside nested arrays and keeps other values', function () {
    $out = (new Redactor())->redactArray([
        'exception' => ['message' => 'no user ada@example.com'],
        'count'     => 3,
        'ok'        => true,
        'nothing'   => null,
    ]);

    expect($out)->toBe([
        'exception' => ['message' => 'no user [email]'],
        'count'     => 3,
        'ok'        => true,
        'nothing'   => null,
    ]);
});
