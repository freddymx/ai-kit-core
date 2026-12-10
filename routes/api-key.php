<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use SolutionForest\AiKit\Http\Controllers\ApiKeyController;

/*
 * Key-authenticated RAG API. Loaded under {api.prefix}/v1 with the "api" group
 * plus the ai-kit.api-key middleware, only when config('ai-kit.features.api')
 * is true. See config/ai-kit.php → api_keys.
 */

Route::post('ask', [ApiKeyController::class, 'ask'])->name('ai-kit.api-key.ask');
Route::post('ask/stream', [ApiKeyController::class, 'stream'])->name('ai-kit.api-key.stream');
Route::post('search', [ApiKeyController::class, 'search'])->name('ai-kit.api-key.search');
