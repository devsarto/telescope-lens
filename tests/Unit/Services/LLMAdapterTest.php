<?php

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use DevSarto\TelescopeSarto\Services\LLMAdapter;

it('parseIntent returns structured result from openai provider', function () {
    // Arrange — mock HTTP response
    $json = json_encode([
        'choices' => [[
            'message' => [
                'content' => json_encode([
                    'cleaned_query' => 'payment failure exception',
                    'filters'       => ['type' => 'exception'],
                    'exclude'       => [],
                    'time_hint'     => '24h',
                ]),
            ],
        ]],
    ]);

    $mock = new MockHandler([new Response(200, [], $json)]);
    $client = new Client(['handler' => HandlerStack::create($mock)]);

    $adapter = new LLMAdapter('openai', 'fake-api-key', $client);

    // Act
    $result = $adapter->parseIntent('payment failure errors last day');

    // Assert
    expect($result['cleaned_query'])->toBe('payment failure exception')
        ->and($result['filters'])->toHaveKey('type', 'exception')
        ->and($result['time_hint'])->toBe('24h');
});

it('parseIntent returns structured result from ollama provider', function () {
    // Arrange
    $json = json_encode([
        'message' => [
            'content' => json_encode([
                'cleaned_query' => 'slow sql queries',
                'filters'       => ['type' => 'query'],
                'exclude'       => [],
                'time_hint'     => null,
            ]),
        ],
    ]);

    $mock = new MockHandler([new Response(200, [], $json)]);
    $client = new Client(['handler' => HandlerStack::create($mock)]);

    $adapter = new LLMAdapter('ollama', null, $client);

    // Act
    $result = $adapter->parseIntent('show me slow queries');

    // Assert
    expect($result['cleaned_query'])->toBe('slow sql queries');
});

it('parseIntent throws RuntimeException when response is not valid JSON', function () {
    // Arrange
    $mock = new MockHandler([new Response(200, [], 'not valid json at all')]);
    $client = new Client(['handler' => HandlerStack::create($mock)]);

    $adapter = new LLMAdapter('openai', 'key', $client);

    // Act & Assert
    expect(fn () => $adapter->parseIntent('test query'))->toThrow(\RuntimeException::class);
});

it('parseIntent extracts JSON even when wrapped in markdown code block', function () {
    // Arrange — LLM wraps response in ```json ... ``` block
    $inner = json_encode(['cleaned_query' => 'exceptions', 'filters' => [], 'exclude' => [], 'time_hint' => null]);
    $content = "```json\n{$inner}\n```";

    $json = json_encode(['choices' => [['message' => ['content' => $content]]]]);
    $mock = new MockHandler([new Response(200, [], $json)]);
    $client = new Client(['handler' => HandlerStack::create($mock)]);

    $adapter = new LLMAdapter('openai', 'key', $client);

    // Act
    $result = $adapter->parseIntent('any query');

    // Assert — should parse correctly despite markdown wrapper
    expect($result['cleaned_query'])->toBe('exceptions');
});
