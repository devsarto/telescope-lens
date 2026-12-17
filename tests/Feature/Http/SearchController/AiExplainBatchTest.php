<?php

use DevSarto\TelescopeLens\Services\LLMAdapter;
use DevSarto\TelescopeLens\Tests\Fixtures\TelescopeEntryFactory;

beforeEach(function () {
    $this->batchId = 'ai-explain-test-' . uniqid();
    config(['telescope-lens.llm.driver' => '']);
    config(['telescope-lens.llm.openai.api_key' => '']);
});

it('returns 404 for an unknown batch_id', function () {
    $response = $this->postJson('/telescope-lens/batches/nonexistent-batch-xyz/ai-explain');
    $response->assertStatus(404);
});

it('returns available=false when no LLM driver is configured', function () {
    TelescopeEntryFactory::new()
        ->type('request')
        ->batchId($this->batchId)
        ->content(['method' => 'GET', 'uri' => '/api/orders', 'response_status' => 200, 'duration' => 50])
        ->create();

    $response = $this->postJson("/telescope-lens/batches/{$this->batchId}/ai-explain");

    $response->assertStatus(200);
    $response->assertJsonStructure(['available', 'reason', 'digest' => ['primary', 'performance']]);
    expect($response->json('available'))->toBeFalse();
});

it('returns LLM explanation when driver is configured and chat succeeds', function () {
    config(['telescope-lens.llm.driver' => 'openai']);
    config(['telescope-lens.llm.openai.api_key' => 'test-key']);

    $mock = Mockery::mock(LLMAdapter::class);
    $mock->shouldReceive('chat')->once()->andReturn('**Bottleneck**: slow query at OrderController.php:42.');
    app()->instance(LLMAdapter::class, $mock);

    TelescopeEntryFactory::new()
        ->type('request')
        ->batchId($this->batchId)
        ->content(['method' => 'GET', 'uri' => '/api/orders', 'response_status' => 200, 'duration' => 1500])
        ->create();

    $response = $this->postJson("/telescope-lens/batches/{$this->batchId}/ai-explain");

    $response->assertStatus(200);
    expect($response->json('available'))->toBeTrue();
    expect($response->json('explanation'))->toContain('Bottleneck');
});

it('returns available=false when chat throws', function () {
    config(['telescope-lens.llm.driver' => 'openai']);
    config(['telescope-lens.llm.openai.api_key' => 'test-key']);

    $mock = Mockery::mock(LLMAdapter::class);
    $mock->shouldReceive('chat')->once()->andThrow(new RuntimeException('upstream 503'));
    app()->instance(LLMAdapter::class, $mock);

    TelescopeEntryFactory::new()
        ->type('request')
        ->batchId($this->batchId)
        ->content(['method' => 'GET', 'uri' => '/api/orders', 'response_status' => 200, 'duration' => 50])
        ->create();

    $response = $this->postJson("/telescope-lens/batches/{$this->batchId}/ai-explain");

    $response->assertStatus(200);
    expect($response->json('available'))->toBeFalse();
    expect($response->json('reason'))->toContain('AI provider');
});

it('does not start a paid AI call from a GET request', function () {
    $this->getJson("/telescope-lens/batches/{$this->batchId}/ai-explain")->assertStatus(405);
});
