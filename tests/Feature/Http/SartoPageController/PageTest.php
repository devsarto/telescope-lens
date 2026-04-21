<?php

it('returns 200 at the sarto page route', function () {
    // Act
    $response = $this->get('/telescope-sarto');

    // Assert
    $response->assertStatus(200);
});

it('page contains Alpine.js component marker', function () {
    // Act
    $response = $this->get('/telescope-sarto');

    // Assert
    $response->assertSee('telescopeSartoPage', false);
    $response->assertSee('x-data', false);
});

it('page contains search input', function () {
    // Act
    $response = $this->get('/telescope-sarto');

    // Assert
    $response->assertSee('ts-search-input', false);
});

it('page contains links back to native telescope pages', function () {
    // Act
    $response = $this->get('/telescope-sarto');

    // Assert
    // Sidebar links back to telescope
    $response->assertSee('telescope', false);
    $response->assertSee('Back to Telescope', false);
});

it('page contains batch tree and timeline UI markers', function () {
    // Act
    $response = $this->get('/telescope-sarto');

    // Assert
    $response->assertSee('batch-tree', false);
    $response->assertSee('timeline', false);
    $response->assertSee('Batch Tree', false);
    $response->assertSee('Timeline', false);
});
