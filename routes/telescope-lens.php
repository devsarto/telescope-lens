<?php

use Illuminate\Support\Facades\Route;
use DevSarto\TelescopeLens\Http\Controllers\IssueController;
use DevSarto\TelescopeLens\Http\Controllers\JobsController;
use DevSarto\TelescopeLens\Http\Controllers\PagesController;
use DevSarto\TelescopeLens\Http\Controllers\SearchController;
use DevSarto\TelescopeLens\Http\Controllers\LensPageController;

Route::get('/',            [LensPageController::class, '__invoke']);
Route::get('/search',         [SearchController::class, 'search']);
Route::get('/search/similar', [SearchController::class, 'searchSimilar']);
Route::get('/entries',        [SearchController::class, 'entries']);
Route::get('/entries/{uuid}', [SearchController::class, 'show']);
Route::get('/batch-tree',     [SearchController::class, 'batchTree']);
Route::get('/sequence',       [SearchController::class, 'sequence']);
Route::get('/batches/{batchId}/explain', [SearchController::class, 'explainBatch']);
Route::get('/types',          [SearchController::class, 'types']);
Route::get('/tags',           [SearchController::class, 'tags']);

// Issues — grouped exceptions with a lifecycle. The POST routes change state and
// need the CSRF token when the `web` middleware group is used (the SPA sends it).
Route::get('/releases',              [IssueController::class, 'releases']);
Route::get('/performance',           [IssueController::class, 'performance']);
Route::get('/performance/series',    [IssueController::class, 'performanceSeries']);
Route::get('/performance/requests',  [IssueController::class, 'performanceRequests']);
Route::get('/jobs',                  [JobsController::class, 'index']);
Route::get('/jobs/runs',             [JobsController::class, 'runs']);
Route::get('/overview',              [PagesController::class, 'overview']);
Route::get('/badges',                [PagesController::class, 'badges']);
Route::get('/releases/issues',       [PagesController::class, 'releaseIssues']);
Route::get('/http',                  [PagesController::class, 'http']);
Route::get('/queries',               [PagesController::class, 'queries']);
Route::get('/alerts',                [PagesController::class, 'alerts']);
Route::get('/apps',                  [IssueController::class, 'apps']);
Route::get('/issues',                [IssueController::class, 'index']);
Route::get('/issues/overview',     [IssueController::class, 'overview']);
Route::get('/issues/{id}',           [IssueController::class, 'show'])->whereNumber('id');
Route::get('/issues/{id}/test',      [IssueController::class, 'failingTest'])->whereNumber('id');

// Changes, and AI calls that cost money. They are POST, so the `web` group checks the CSRF token.
// With `authorization.manage_gate` set, these need that gate on top of the one for viewing.
Route::middleware(\DevSarto\TelescopeLens\Http\Middleware\AuthorizeIssueChanges::class)->group(function () {
    Route::post('/batches/{batchId}/ai-explain', [SearchController::class, 'aiExplainBatch']);
    Route::post('/issues/{id}/analyse',  [IssueController::class, 'analyse'])->whereNumber('id');
    Route::post('/issues/bulk',          [IssueController::class, 'bulk']);
    Route::delete('/issues/{id}',        [IssueController::class, 'destroy'])->whereNumber('id');
    Route::post('/issues/{id}/status',   [IssueController::class, 'updateStatus'])->whereNumber('id');
    Route::post('/issues/{id}/assign',   [IssueController::class, 'assign'])->whereNumber('id');
    Route::post('/issues/{id}/comments', [IssueController::class, 'comment'])->whereNumber('id');
    Route::post('/issues/{id}/snooze',   [IssueController::class, 'snooze'])->whereNumber('id');
    Route::post('/issues/{id}/merge',    [IssueController::class, 'merge'])->whereNumber('id');
    Route::post('/issues/{id}/unmerge',  [IssueController::class, 'unmerge'])->whereNumber('id');
    Route::post('/issues/{id}/ticket',   [IssueController::class, 'ticket'])->whereNumber('id');
});
