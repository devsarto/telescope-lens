<?php

it('returns 200 at the sarto page route', function () {
    // Act
    $response = $this->get('/telescope-lens');

    // Assert
    $response->assertStatus(200);
});

it('page contains Alpine.js component marker', function () {
    // Act
    $response = $this->get('/telescope-lens');

    // Assert
    $response->assertSee('telescopeLensPage', false);
    $response->assertSee('x-data', false);
});

it('page contains search input', function () {
    // Act
    $response = $this->get('/telescope-lens');

    // Assert
    $response->assertSee('ts-search-input', false);
});

it('page contains links back to native telescope pages', function () {
    // Act
    $response = $this->get('/telescope-lens');

    // Assert
    // Lens is its own app: no "Back to Telescope" link in the header.
    $response->assertSee('telescope', false);
    $response->assertDontSee('Back to Telescope', false);
});

it('page contains batch tree and timeline UI markers', function () {
    // Act
    $response = $this->get('/telescope-lens');

    // Assert
    $response->assertSee('batch-tree', false);
    $response->assertSee('timeline', false);
    $response->assertSee('Batch Tree', false);
    $response->assertSee('Timeline', false);
});

it('passes ai_available as true when embedding provider is not none', function () {
    config()->set('telescope-lens.embedding.provider', 'ollama');

    $response = $this->get('/telescope-lens');

    $response->assertStatus(200);
    // The view injects AI_AVAILABLE as a JS constant
    $response->assertSee('AI_AVAILABLE', false);
    $response->assertSee('true', false);
});

it('passes ai_available as false when embedding provider is none', function () {
    config()->set('telescope-lens.embedding.provider', 'none');

    $response = $this->get('/telescope-lens');

    $response->assertStatus(200);
    $response->assertSee('AI_AVAILABLE', false);
    // When disabled the JS constant is false
    $response->assertSee('false', false);
});

it('renders the issues view and its switch', function () {
    $response = $this->get('/telescope-lens');

    $response->assertStatus(200);
    $response->assertSee('ISSUES_ENABLED  = true', false);
    $response->assertSee('ts-view-switch', false);
    $response->assertSee('Recent occurrences', false);
    $response->assertSee('X-CSRF-TOKEN', false);
    $response->assertSee('v' . DevSarto\TelescopeLens\TelescopeLens::VERSION, false);
});

it('tells the page when issue tracking is disabled', function () {
    config()->set('telescope-lens.issues.enabled', false);

    $this->get('/telescope-lens')->assertSee('ISSUES_ENABLED  = false', false);
});

it('gives the issue context and failing-test blocks readable text in dark mode', function () {
    // Dark mode set their background but kept the light theme's near-black text.
    $this->get('/telescope-lens')->assertSee('.ts-dark .ts-issue-context { color: var(--ts-text); }', false);
});

it('groups duplicate queries by Telescope\'s query hash, as the server counts them', function () {
    // Grouping by the SQL with values filled in split one N+1 into many groups of one.
    $this->get('/telescope-lens')->assertSee('(e.content && e.content.hash) || e.family_hash', false);
});

it('page includes the timeline bar helper that the timeline draws from', function () {
    // The Node tests run that helper as a file; this proves the page ships the same file and the timeline calls it.
    $page = $this->get('/telescope-lens')->assertOk()->getContent();

    expect($page)->toContain('function lensTimelineBars(')
        ->and($page)->toContain('lensTimelineBars(t.entries, t.primary_uuid')
        ->and($page)->toContain('ts-wf-bar');
});
