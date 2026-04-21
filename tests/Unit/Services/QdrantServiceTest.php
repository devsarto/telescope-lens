<?php

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use DevSarto\TelescopeSarto\Services\QdrantService;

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

it('searchByFamilyHash scrolls Qdrant with family_hash payload filter', function () {
    // Arrange
    $requestBody = null;
    $mock = new MockHandler([
        new Response(200, [], json_encode(['result' => ['points' => []]])),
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
    $service->searchByFamilyHash('abc123hash');

    // Assert — scroll filter must include family_hash = abc123hash
    $mustFilters = $requestBody['filter']['must'] ?? [];
    $hasFamilyFilter = collect($mustFilters)->contains(function ($filter) {
        return ($filter['key'] ?? '') === 'family_hash'
            && ($filter['match']['value'] ?? '') === 'abc123hash';
    });
    expect($hasFamilyFilter)->toBeTrue();
});

it('searchByBatchId scrolls Qdrant with batch_id payload filter', function () {
    // Arrange
    $requestBody = null;
    $mock = new MockHandler([
        new Response(200, [], json_encode(['result' => ['points' => []]])),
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
    $service->searchByBatchId('batch-uuid-001');

    // Assert — scroll filter must include batch_id = batch-uuid-001
    $mustFilters = $requestBody['filter']['must'] ?? [];
    $hasBatchFilter = collect($mustFilters)->contains(function ($filter) {
        return ($filter['key'] ?? '') === 'batch_id'
            && ($filter['match']['value'] ?? '') === 'batch-uuid-001';
    });
    expect($hasBatchFilter)->toBeTrue();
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
