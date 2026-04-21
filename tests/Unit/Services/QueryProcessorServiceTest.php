<?php

use DevSarto\TelescopeSarto\Services\LLMAdapter;
use DevSarto\TelescopeSarto\Services\QueryProcessorService;

afterEach(function () {
    Mockery::close();
});

it('returns structured intent from LLM response', function () {
    // Arrange — mock LLMAdapter to return parsed intent
    $llm = Mockery::mock(LLMAdapter::class);
    $llm->shouldReceive('parseIntent')
        ->once()
        ->with('payment gateway timeout errors')
        ->andReturn([
            'cleaned_query' => 'payment gateway timeout exception',
            'filters'       => ['type' => 'exception'],
            'exclude'       => [],
            'time_hint'     => '24h',
        ]);

    $service = new QueryProcessorService($llm);

    // Act
    $result = $service->process('payment gateway timeout errors');

    // Assert
    expect($result['cleaned_query'])->toBe('payment gateway timeout exception')
        ->and($result['filters'])->toBe(['type' => 'exception'])
        ->and($result['time_hint'])->toBe('24h');
});

it('falls back to raw query when LLM throws', function () {
    // Arrange
    $llm = Mockery::mock(LLMAdapter::class);
    $llm->shouldReceive('parseIntent')->andThrow(new \RuntimeException('LLM unavailable'));

    $service = new QueryProcessorService($llm);

    // Act
    $result = $service->process('slow database queries');

    // Assert — graceful fallback
    expect($result['cleaned_query'])->toBe('slow database queries')
        ->and($result['filters'])->toBe([])
        ->and($result['exclude'])->toBe([])
        ->and($result['time_hint'])->toBeNull();
});

it('falls back when LLM is disabled in config', function () {
    // Arrange — LLM disabled
    config(['telescope-sarto.query_processing.enabled' => false]);

    $llm = Mockery::mock(LLMAdapter::class);
    $llm->shouldNotReceive('parseIntent');

    $service = new QueryProcessorService($llm);

    // Act
    $result = $service->process('failed jobs last hour');

    // Assert
    expect($result['cleaned_query'])->toBe('failed jobs last hour');
});

it('caches the LLM result for the same query', function () {
    // Arrange — LLM should only be called once
    $llm = Mockery::mock(LLMAdapter::class);
    $llm->shouldReceive('parseIntent')
        ->once() // only once — second call should come from cache
        ->andReturn(['cleaned_query' => 'test', 'filters' => [], 'exclude' => [], 'time_hint' => null]);

    $service = new QueryProcessorService($llm);

    // Act
    $service->process('same query');
    $service->process('same query');

    // Assert — Mockery verifies only 1 call
    Mockery::close();
    expect(true)->toBeTrue();
});
