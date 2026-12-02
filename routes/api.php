<?php

use App\Http\Controllers\Api\AlertIngestController;
use Illuminate\Support\Facades\Route;

// Alert ingestion (FR-1). No session, no cookies, no CSRF: a source proves itself with its own key.
// Order matters: the IP limit runs first so key guessing is slowed before any key is checked.
Route::post('/v1/alerts', [AlertIngestController::class, 'store'])
    ->middleware(['throttle:alert-api-ip', 'source.key', 'throttle:alert-api-source'])
    ->name('api.alerts.store');
