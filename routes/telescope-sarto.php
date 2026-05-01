<?php

use Illuminate\Support\Facades\Route;
use DevSarto\TelescopeSarto\Http\Controllers\SearchController;
use DevSarto\TelescopeSarto\Http\Controllers\SartoPageController;

Route::get('/',            [SartoPageController::class, '__invoke']);
Route::get('/search',         [SearchController::class, 'search']);
Route::get('/search/similar', [SearchController::class, 'searchSimilar']);
Route::get('/entries',        [SearchController::class, 'entries']);
Route::get('/entries/{uuid}', [SearchController::class, 'show']);
Route::get('/batch-tree',     [SearchController::class, 'batchTree']);
Route::get('/sequence',       [SearchController::class, 'sequence']);
Route::get('/batches/{batchId}/explain', [SearchController::class, 'explainBatch']);
Route::post('/batches/{batchId}/ai-explain', [SearchController::class, 'aiExplainBatch']);
Route::get('/types',          [SearchController::class, 'types']);
Route::get('/tags',           [SearchController::class, 'tags']);
