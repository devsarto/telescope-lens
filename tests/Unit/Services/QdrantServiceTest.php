<?php

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use DevSarto\TelescopeLens\Services\QdrantService;

function makeQdrantService(array $responses): QdrantService
{
    $mock = new MockHandler($responses);
    $handlerStack = HandlerStack::create($mock);
    $client = new Client(['handler' => $handlerStack]);

    $service = new QdrantService('localhost', 6333);

    // Inject mock client via reflection
    $reflection = new ReflectionClass($service);
    $property = $reflection->getProperty('client');
    $property->setAccessible(true);
    $property->setValue($service, $client);

    return $service;
}

it('search returns array of UUIDs from Qdrant results', function () {
    // Arrange
    $uuid1 = '550e8400-e29b-41d4-a716-446655440001';
    $uuid2 = '550e8400-e29b-41d4-a716-446655440002';
    $qdrant = makeQdrantService([
        new Response(200, [], json_encode([
            'result' => [
                ['id' => $uuid1, 'score' => 0.95],
                ['id' => $uuid2, 'score' => 0.87],
            ],
        ])),
    ]);

    // Act
    $results = $qdrant->search([0.1, 0.2, 0.3]);

    // Assert
    expect($results)->toContain($uuid1)->toContain($uuid2);
});

it('searchIndexableEntries adds should_display_on_index filter to the Qdrant request', function () {
    // Arrange
    $requestBody = null;
    $mock = new MockHandler([
        new Response(200, [], json_encode(['result' => []])),
    ]);
    $handlerStack = HandlerStack::create($mock);

    // Capture the request body
    $handlerStack->push(function (callable $handler) use (&$requestBody) {
        return function ($request, $options) use ($handler, &$requestBody) {
            $requestBody = json_decode($request->getBody()->getContents(), true);
            return $handler($request, $options);
        };
    }, 'capture');

    $client = new Client(['handler' => $handlerStack]);
    $service = new QdrantService('localhost', 6333);
    $reflection = new ReflectionClass($service);
    $property = $reflection->getProperty('client');
    $property->setAccessible(true);
    $property->setValue($service, $client);

    // Act
    $service->searchIndexableEntries([0.1, 0.2], []);

    // Assert — Qdrant payload must include should_display_on_index: true
    $mustFilters = $requestBody['filter']['must'] ?? [];
    $hasIndexFilter = collect($mustFilters)->contains(function ($filter) {
        return ($filter['key'] ?? '') === 'should_display_on_index'
            && ($filter['match']['value'] ?? null) === true;
    });
    expect($hasIndexFilter)->toBeTrue();
});

it('search builds must_not filter from exclude array', function () {
    // Arrange
    $requestBody = null;
    $mock = new MockHandler([
        new Response(200, [], json_encode(['result' => []])),
    ]);
    $handlerStack = HandlerStack::create($mock);
    $handlerStack->push(function (callable $handler) use (&$requestBody) {
        return function ($request, $options) use ($handler, &$requestBody) {
            $requestBody = json_decode($request->getBody()->getContents(), true);
            return $handler($request, $options);
        };
    }, 'capture');

    $client = new Client(['handler' => $handlerStack]);
    $service = new QdrantService('localhost', 6333);
    $reflection = new ReflectionClass($service);
    $property = $reflection->getProperty('client');
    $property->setAccessible(true);
    $property->setValue($service, $client);

    // Act
    $service->search([0.1, 0.2], ['type' => 'request'], ['slow' => true]);

    // Assert
    expect($requestBody['filter']['must'])->not->toBeEmpty();
    expect($requestBody['filter']['must_not'])->not->toBeEmpty();
});

it('search treats numeric exclude values as entry type exclusions', function () {
    $requestBody = null;
    $mock = new MockHandler([
        new Response(200, [], json_encode(['result' => []])),
    ]);
    $handlerStack = HandlerStack::create($mock);
    $handlerStack->push(function (callable $handler) use (&$requestBody) {
        return function ($request, $options) use ($handler, &$requestBody) {
            $requestBody = json_decode($request->getBody()->getContents(), true);
            return $handler($request, $options);
        };
    }, 'capture');

    $client = new Client(['handler' => $handlerStack]);
    $service = new QdrantService('localhost', 6333);
    $reflection = new ReflectionClass($service);
    $property = $reflection->getProperty('client');
    $property->setAccessible(true);
    $property->setValue($service, $client);

    $service->search([0.1, 0.2], [], ['request']);

    expect($requestBody['filter']['must_not'][0]['key'])->toBe('type')
        ->and($requestBody['filter']['must_not'][0]['match']['value'])->toBe('request');
});

it('upsertBatch strips content and user data from Qdrant payload', function () {
    $requestBody = null;
    $mock = new MockHandler([
        new Response(200, [], json_encode(['result' => []])),
    ]);
    $handlerStack = HandlerStack::create($mock);
    $handlerStack->push(function (callable $handler) use (&$requestBody) {
        return function ($request, $options) use ($handler, &$requestBody) {
            $requestBody = json_decode($request->getBody()->getContents(), true);
            return $handler($request, $options);
        };
    }, 'capture');

    $client = new Client(['handler' => $handlerStack]);
    $service = new QdrantService('localhost', 6333);
    $reflection = new ReflectionClass($service);
    $property = $reflection->getProperty('client');
    $property->setAccessible(true);
    $property->setValue($service, $client);

    $service->upsertBatch([new \DevSarto\TelescopeLens\Dtos\VectorPoint(
        uuid:    'batch-pii-001',
        vector:  [0.1, 0.2],
        payload: [
            'type'         => 'request',
            'content'      => 'GET /secret?token=abc',
            'search_text'  => 'GET /secret?token=abc',
            'content_hash' => 'abcdef',
            'created_at'   => '2026-01-01 00:00:00',
            'batch_id'     => 'batch-pii-001',
            'user_id'      => 1,
            'status'       => '500',
        ],
    )]);

    $payload = $requestBody['points'][0]['payload'];
    expect($payload)->toHaveKeys(['uuid', 'type', 'batch_id', 'created_at', 'should_display_on_index'])
        ->and($payload)->not->toHaveKeys(['content', 'search_text', 'content_hash', 'user_id', 'status']);
});
