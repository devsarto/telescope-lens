<?php

use DevSarto\TelescopeSarto\Services\LLMAdapter;
use DevSarto\TelescopeSarto\Tests\Fixtures\TelescopeEntryFactory;

beforeEach(function () {
    $this->batchId = 'ai-explain-test-' . uniqid();
    config(['telescope-sarto.llm.driver' => '']);
    config(['telescope-sarto.llm.openai.api_key' => '']);
});

it('returns 404 for an unknown batch_id', function () {
    $response = $this->postJson('/telescope-sarto/batches/nonexistent-batch-xyz/ai-explain');
    $response->assertStatus(404);
});

it('returns available=false when no LLM driver is configured', function () {
    TelescopeEntryFactory::new()
        ->type('request')
        ->batchId($this->batchId)
        ->content(['method' => 'GET', 'uri' => '/api/orders', 'response_status' => 200, 'duration' => 50])
        ->create();

    $response = $this->postJson("/telescope-sarto/batches/{$this->batchId}/ai-explain");

    $response->assertStatus(200);
    $response->assertJsonStructure(['available', 'reason', 'digest' => ['primary', 'performance']]);
    expect($response->json('available'))->toBeFalse();
});

it('returns LLM explanation when driver is configured and chat succeeds', function () {
    config(['telescope-sarto.llm.driver' => 'openai']);
    config(['telescope-sarto.llm.openai.api_key' => 'test-key']);

    $mock = Mockery::mock(LLMAdapter::class);
    $mock->shouldReceive('chat')->once()->andReturn('**Bottleneck**: slow query at OrderController.php:42.');
    app()->instance(LLMAdapter::class, $mock);

    TelescopeEntryFactory::new()
        ->type('request')
        ->batchId($this->batchId)
        ->content(['method' => 'GET', 'uri' => '/api/orders', 'response_status' => 200, 'duration' => 1500])
        ->create();

    $response = $this->postJson("/telescope-sarto/batches/{$this->batchId}/ai-explain");

    $response->assertStatus(200);
    expect($response->json('available'))->toBeTrue();
    expect($response->json('explanation'))->toContain('Bottleneck');
});

it('returns available=false when chat throws', function () {
    config(['telescope-sarto.llm.driver' => 'openai']);
    config(['telescope-sarto.llm.openai.api_key' => 'test-key']);

    $mock = Mockery::mock(LLMAdapter::class);
    $mock->shouldReceive('chat')->once()->andThrow(new RuntimeException('upstream 503'));
    app()->instance(LLMAdapter::class, $mock);

    TelescopeEntryFactory::new()
        ->type('request')
        ->batchId($this->batchId)
        ->content(['method' => 'GET', 'uri' => '/api/orders', 'response_status' => 200, 'duration' => 50])
        ->create();

    $response = $this->postJson("/telescope-sarto/batches/{$this->batchId}/ai-explain");

    $response->assertStatus(200);
    expect($response->json('available'))->toBeFalse();
    expect($response->json('reason'))->toContain('AI provider');
});
