<?php

use DevSarto\TelescopeLens\Mcp\ToolRegistry;
use DevSarto\TelescopeLens\Services\Issues\FailingTestWriter;
use DevSarto\TelescopeLens\Tests\Fixtures\TelescopeEntryFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** An issue whose latest occurrence Telescope still holds, with these entries in its batch. */
function issueWithBatch(array $entries, array $issue = []): object
{
    $batch     = (string) Str::uuid();
    $exception = TelescopeEntryFactory::new()->type('exception')->batchId($batch)->create();
    foreach ($entries as [$type, $content]) {
        TelescopeEntryFactory::new()->type($type)->batchId($batch)->content($content)->create();
    }

    $row = lensIssue($issue);
    DB::connection('testing')->table('telescope_lens_issue_events')->insert([
        'issue_id' => $row->id, 'entry_uuid' => $exception->uuid, 'batch_id' => $batch,
        'culprit' => $row->culprit, 'message' => $row->message, 'occurred_at' => now()->toDateTimeString(),
    ]);

    return $row;
}

function lintPhp(string $source): string
{
    $file = tempnam(sys_get_temp_dir(), 'lens-test-') . '.php';
    file_put_contents($file, $source);
    exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1', $out, $code);
    @unlink($file);

    return $code === 0 ? 'ok' : implode("\n", $out);
}

it('replays the recorded request, with the queries to seed', function () {
    $issue = issueWithBatch([
        ['request', ['method' => 'POST', 'uri' => '/checkout?coupon=X', 'payload' => ['order' => 5, 'password' => '********'],
            'response_status' => 500, 'user' => ['id' => 7], 'headers' => ['cookie' => 'secret-session']]],
        ['query', ['sql' => 'select * from orders where id = 5', 'time' => 1.2]],
    ]);

    $source = app(FailingTestWriter::class)->write($issue->id);

    expect(lintPhp($source))->toBe('ok')
        ->and($source)->toContain("it('does not fail like issue #{$issue->id} on POST /checkout'")
        ->toContain("\$response = \$this->json('POST', '/checkout?coupon=X', \$payload);")
        ->toContain("'order' => 5,")
        ->toContain("'password' => '********',")
        ->toContain('//   select * from orders where id = 5')
        ->toContain('It failed for user 7')
        ->toContain('expect($response->status())->toBeLessThan(500);')
        ->toContain('Thrown at app/Services/PaymentService.php:145')
        ->not->toContain('secret-session');
});

it('writes valid PHP whatever the recorded request holds', function () {
    $hostile = [
        "quote'd"     => "it's \\' ?> <?php system('id'); /* */ \n// next line",
        'nested'      => ['array (' => ') ,', 'list' => ['a', "b\r\nc", null, true, 1.5]],
        "key\nbreaks" => '',
    ];
    $issue = issueWithBatch([
        ['request', ['method' => 'PUT', 'uri' => "/x?a=');system('id');//", 'payload' => $hostile, 'response_status' => 500]],
        ['query', ['sql' => "select '?>' as x\n<?php echo 1;", 'time' => 1]],
    ], ['message' => "boom ?>\n<?php exit;", 'exception_class' => 'App\\Weird']);

    $source = app(FailingTestWriter::class)->write($issue->id);
    expect(lintPhp($source))->toBe('ok');

    // The payload comes back exactly as recorded.
    $export = new ReflectionMethod(FailingTestWriter::class, 'export');
    expect(eval('return ' . $export->invoke(app(FailingTestWriter::class), $hostile) . ';'))->toBe($hostile);
});

it('masks secrets and personal data, as on the way to an LLM', function () {
    $issue = issueWithBatch([
        ['request', ['method' => 'POST', 'uri' => '/invite?email=ann@example.com', 'payload' => ['email' => 'ann@example.com', 'note' => 'token=abcd1234secret'], 'response_status' => 500]],
        ['query', ['sql' => "select * from users where email = 'ann@example.com'", 'time' => 1]],
    ]);

    $source = app(FailingTestWriter::class)->write($issue->id);

    expect($source)->not->toContain('ann@example.com')->not->toContain('abcd1234secret')->toContain('[email]');
});

it('replays an artisan command', function () {
    $issue = issueWithBatch([
        ['command', ['command' => 'reports:send', 'exit_code' => 1,
            'arguments' => ['command' => 'reports:send', 'team' => 'acme'], 'options' => ['force' => true, 'queue' => null, 'dry-run' => false]]],
    ], ['culprit' => 'artisan reports:send']);

    $source = app(FailingTestWriter::class)->write($issue->id);

    expect(lintPhp($source))->toBe('ok')
        ->and($source)->toContain("\$this->artisan('reports:send', [")
        ->toContain("'team' => 'acme',")
        ->toContain("'--force' => true,")
        ->not->toContain('--queue')
        ->not->toContain('dry-run')
        ->toContain('->assertSuccessful();');
});

it('says what is missing when Telescope no longer holds the occurrence', function () {
    $issue = lensIssue();

    $source = app(FailingTestWriter::class)->write($issue->id);

    expect(lintPhp($source))->toBe('ok')
        ->and($source)->toContain('Telescope no longer holds an occurrence')
        ->toContain('markTestIncomplete(');
    expect(app(FailingTestWriter::class)->write(99999))->toBeNull();
});

it('is offered as an MCP tool and an artisan command', function () {
    $issue = issueWithBatch([['request', ['method' => 'GET', 'uri' => '/orders', 'payload' => [], 'response_status' => 500]]]);

    expect(app(ToolRegistry::class)->handle('write_failing_test', ['id' => $issue->id]))->toContain("\$this->json('GET', '/orders', \$payload);")
        ->and(app(ToolRegistry::class)->handle('write_failing_test', ['id' => 99999]))->toBe('Issue #99999 not found.');

    $this->artisan('telescope-lens:issues:test', ['id' => $issue->id])
        ->expectsOutputToContain('does not fail like issue')
        ->assertSuccessful();
    $this->artisan('telescope-lens:issues:test', ['id' => 99999])->assertFailed();
});
