<?php

use Illuminate\Support\Facades\Route;
use DevSarto\TelescopeSarto\Http\Controllers\SearchController;
use DevSarto\TelescopeSarto\Http\Controllers\SartoPageController;

Route::get('/',            [SartoPageController::class, '__invoke']);
Route::get('/search',         [SearchController::class, 'search']);
Route::get('/entries',        [SearchController::class, 'entries']);
Route::get('/entries/{uuid}', [SearchController::class, 'show']);
Route::get('/family',         [SearchController::class, 'searchByFamily']);
Route::get('/batch',          [SearchController::class, 'searchByBatch']);
Route::get('/batch-tree',     [SearchController::class, 'batchTree']);
Route::get('/sequence',       [SearchController::class, 'sequence']);
Route::get('/types',          [SearchController::class, 'types']);
Route::get('/tags',           [SearchController::class, 'tags']);
