<?php

use DevSarto\TelescopeLens\Mcp\EntryText;
use DevSarto\TelescopeLens\Mcp\ToolRegistry;
use DevSarto\TelescopeLens\Tests\Fixtures\TelescopeEntryFactory;
use DevSarto\TelescopeLens\Traits\GeneratesSearchText;

/*
 * Job entries in the shape Telescope's JobWatcher writes: the job's name under `name`, and
 * once it failed, `exception` as an array. Search, the AI digest and the MCP tools all read
 * the name and the failure from there.
 */

function jobSearchText(object $entry): string
{
    return (new class {
        use GeneratesSearchText;

        public function generate(object $entry): string
        {
            return $this->generateSearchText($entry);
        }
    })->generate($entry);
}

it('indexes a failed job by its name and by why it failed', function () {
    $entry = TelescopeEntryFactory::new()->type('job')
        ->content(TelescopeEntryFactory::failedJobContent('App\\Jobs\\ProcessPayment', 'Gateway timed out after 30s'))
        ->create();

    expect(jobSearchText($entry))
        ->toContain('Process Payment')
        ->toContain('App\\Jobs\\ProcessPayment')
        ->toContain('failed')
        ->toContain('exception=Gateway timed out after 30s')
        ->not->toContain('UnknownJob');
});

it('still indexes job entries in the older shapes', function () {
    $legacy = TelescopeEntryFactory::new()->type('job')
        ->content(['status' => 'failed', 'displayName' => 'App\\Jobs\\SyncOrders', 'exception' => 'Connection refused'])
        ->create();

    expect(jobSearchText($legacy))->toContain('Sync Orders')->toContain('exception=Connection refused');
});

it('names the job in the AI digest of a batch led by a job', function () {
    config(['telescope-lens.llm.driver' => '']);
    $batch = 'job-digest-batch';
    TelescopeEntryFactory::new()->type('job')->batchId($batch)
        ->content(TelescopeEntryFactory::failedJobContent('App\\Jobs\\ProcessPayment', 'Gateway timed out'))
        ->create();

    $response = $this->postJson("/telescope-lens/batches/{$batch}/ai-explain")->assertOk();

    expect($response->json('digest.primary'))->toMatchArray(['kind' => 'job', 'name' => 'App\\Jobs\\ProcessPayment', 'status' => 'failed', 'queue' => 'payments']);

    $explain = $this->getJson("/telescope-lens/batches/{$batch}/explain")->assertOk();
    expect($explain->json('primary_summary'))->toBe('App\\Jobs\\ProcessPayment [failed]');
});

it('names the job in MCP entry lists and entry details', function () {
    $entry = TelescopeEntryFactory::new()->type('job')->batchId('mcp-job-batch')
        ->content(['updated_batch_id' => 'mcp-worker-batch', 'attempt' => 2, 'status' => 'processed'] + TelescopeEntryFactory::failedJobContent('App\\Jobs\\ProcessPayment', 'x'))
        ->create();

    expect(EntryText::summary(['type' => 'job', 'content' => json_decode($entry->content, true)]))
        ->toContain('App\\Jobs\\ProcessPayment');

    $text = app(ToolRegistry::class)->handle('get_telescope_entry', ['uuid' => $entry->uuid]);

    expect($text)->toContain('Ran in:  mcp-worker-batch')->toContain('Attempt: 2');
});
