<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(DevSarto\TelescopeLens\Tests\TestCase::class)->in('Feature', 'Unit');

/**
 * An entry in the normalised shape the service provider hands to the listener
 * and the issue recorder.
 */
function lensEntry(string $type, array $content = [], ?string $batchId = null, ?string $createdAt = null): object
{
    return (object) [
        'uuid'       => (string) Str::uuid(),
        'type'       => $type,
        'content'    => json_encode($content),
        'batch_id'   => $batchId ?? (string) Str::uuid(),
        'created_at' => $createdAt ?? now()->toDateTimeString(),
    ];
}

function lensException(array $overrides = [], ?string $batchId = null, ?string $createdAt = null): object
{
    return lensEntry('exception', $overrides + [
        'class'   => 'RuntimeException',
        'file'    => 'app/Services/PaymentService.php',
        'line'    => 145,
        'message' => 'Payment gateway timeout',
        'trace'   => [
            ['file' => 'app/Services/PaymentService.php', 'line' => 145],
            ['file' => 'app/Http/Controllers/PaymentController.php', 'line' => 67],
            ['file' => 'vendor/laravel/framework/src/Illuminate/Routing/Controller.php', 'line' => 54],
        ],
    ], $batchId, $createdAt);
}

function lensIssues(): \Illuminate\Database\Query\Builder
{
    return DB::connection('testing')->table('telescope_lens_issues');
}

/** Inserts an issue row directly, for tests that start from an existing issue. */
function lensIssue(array $overrides = []): object
{
    $now = now()->toDateTimeString();
    $id  = lensIssues()->insertGetId($overrides + [
        'fingerprint'     => sha1((string) Str::uuid()),
        'environment'     => 'testing',
        'status'          => 'unresolved',
        'exception_class' => 'App\\Exceptions\\PaymentFailed',
        'message'         => 'Card was declined',
        'file'            => 'app/Services/PaymentService.php',
        'line'            => 145,
        'culprit'         => 'POST /checkout',
        'occurrences'     => 3,
        'users_affected'  => 2,
        'first_seen_at'   => $now,
        'last_seen_at'    => $now,
        'created_at'      => $now,
        'updated_at'      => $now,
    ]);

    return lensIssues()->where('id', $id)->first();
}
