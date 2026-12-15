<?php

use DevSarto\TelescopeLens\Services\Issues\IssueFingerprinter;
use DevSarto\TelescopeLens\TelescopeLens;

/**
 * Copies the fixture service into a fake release directory, optionally
 * shifting every line down to simulate an unrelated edit above the method.
 */
function releaseFile(string $release, int $shiftLines = 0): string
{
    $dir = sys_get_temp_dir() . '/telescope-lens-tests/releases/' . $release . '/app/Services';
    @mkdir($dir, 0777, true);

    $source = file_get_contents(__DIR__ . '/../../../Fixtures/src/PaymentService.php');
    $source = str_replace("<?php\n", "<?php\n" . str_repeat("// padding\n", $shiftLines), $source);
    file_put_contents($dir . '/PaymentService.php', $source);

    return $dir . '/PaymentService.php';
}

afterEach(fn () => TelescopeLens::fingerprintUsing(null));

it('groups the same throw site across release directories and shifted line numbers', function () {
    $fingerprinter = app(IssueFingerprinter::class);

    $v1 = releaseFile('20260101');        // `throw` in charge() is on line 10
    $v2 = releaseFile('20260215', 7);     // same code, 7 lines lower, different directory

    $a = $fingerprinter->fingerprint(['class' => 'RuntimeException', 'file' => $v1, 'line' => 10, 'trace' => []]);
    $b = $fingerprinter->fingerprint(['class' => 'RuntimeException', 'file' => $v2, 'line' => 17, 'trace' => []]);

    expect($a['hash'])->toBe($b['hash']);
    expect($a['frames'][0]['file'])->toBe('app/Services/PaymentService.php');
    expect($a['frames'][0]['symbol'])->toBe('App\\Services\\PaymentService@charge');
});

it('separates different methods of the same file', function () {
    $fingerprinter = app(IssueFingerprinter::class);
    $file = releaseFile('20260101');

    $charge = $fingerprinter->fingerprint(['class' => 'RuntimeException', 'file' => $file, 'line' => 10, 'trace' => []]);
    $refund = $fingerprinter->fingerprint(['class' => 'RuntimeException', 'file' => $file, 'line' => 16, 'trace' => []]);

    expect($refund['frames'][0]['symbol'])->toBe('App\\Services\\PaymentService@refund');
    expect($charge['hash'])->not->toBe($refund['hash']);
});

it('separates different exception classes thrown from the same place', function () {
    $fingerprinter = app(IssueFingerprinter::class);
    $file = releaseFile('20260101');

    $a = $fingerprinter->fingerprint(['class' => 'RuntimeException', 'file' => $file, 'line' => 10, 'trace' => []]);
    $b = $fingerprinter->fingerprint(['class' => 'LogicException', 'file' => $file, 'line' => 10, 'trace' => []]);

    expect($a['hash'])->not->toBe($b['hash']);
});

it('fingerprints on application frames and ignores vendor frames', function () {
    $fingerprinter = app(IssueFingerprinter::class);
    $app = releaseFile('20260101');

    $base = [
        'class' => 'Illuminate\\Database\\QueryException',
        'file'  => '/srv/releases/1/vendor/laravel/framework/src/Illuminate/Database/Connection.php',
        'line'  => 825,
    ];

    $viaCharge = $fingerprinter->fingerprint($base + ['trace' => [
        ['file' => '/srv/releases/1/vendor/laravel/framework/src/Illuminate/Database/Connection.php', 'line' => 779],
        ['file' => $app, 'line' => 10],
    ]]);
    $viaRefund = $fingerprinter->fingerprint($base + ['trace' => [
        ['file' => '/srv/releases/1/vendor/laravel/framework/src/Illuminate/Database/Connection.php', 'line' => 779],
        ['file' => $app, 'line' => 16],
    ]]);

    expect($viaCharge['frames'][0]['in_app'])->toBeFalse();
    expect($viaCharge['frames'][0]['file'])->toBe('vendor/laravel/framework/src/Illuminate/Database/Connection.php');
    expect($viaCharge['frames'][2]['in_app'])->toBeTrue();
    expect($viaCharge['hash'])->not->toBe($viaRefund['hash']);
});

it('falls back to the file path, without the line number, when the source cannot be read', function () {
    $fingerprinter = app(IssueFingerprinter::class);

    $a = $fingerprinter->fingerprint(['class' => 'RuntimeException', 'file' => 'app/Missing.php', 'line' => 10, 'trace' => []]);
    $b = $fingerprinter->fingerprint(['class' => 'RuntimeException', 'file' => 'app/Missing.php', 'line' => 99, 'trace' => []]);
    $c = $fingerprinter->fingerprint(['class' => 'RuntimeException', 'file' => 'app/Other.php', 'line' => 10, 'trace' => []]);

    expect($a['frames'][0]['symbol'])->toBeNull();
    expect($a['hash'])->toBe($b['hash']);
    expect($a['hash'])->not->toBe($c['hash']);
});

it('strips the application base path', function () {
    $fingerprinter = app(IssueFingerprinter::class);

    expect($fingerprinter->relativePath(base_path('app/Models/User.php')))->toBe('app/Models/User.php');
    expect($fingerprinter->relativePath('routes/web.php'))->toBe('routes/web.php');
});

it('lets the application override the grouping key', function () {
    TelescopeLens::fingerprintUsing(fn (array $content, string $default) => $content['class'] === 'App\\Exceptions\\Timeout'
        ? 'all-timeouts'
        : null);

    $fingerprinter = app(IssueFingerprinter::class);

    $a = $fingerprinter->fingerprint(['class' => 'App\\Exceptions\\Timeout', 'file' => 'app/A.php', 'line' => 1, 'trace' => []]);
    $b = $fingerprinter->fingerprint(['class' => 'App\\Exceptions\\Timeout', 'file' => 'app/B.php', 'line' => 2, 'trace' => []]);
    $c = $fingerprinter->fingerprint(['class' => 'RuntimeException', 'file' => 'app/A.php', 'line' => 1, 'trace' => []]);
    $d = $fingerprinter->fingerprint(['class' => 'RuntimeException', 'file' => 'app/B.php', 'line' => 1, 'trace' => []]);

    expect($a['hash'])->toBe($b['hash']);
    expect($c['hash'])->not->toBe($d['hash']);
});
