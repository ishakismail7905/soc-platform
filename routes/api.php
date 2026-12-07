<?php

use App\Http\Controllers\Api\AlertIngestController;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;

// Alert ingestion (FR-1). No session, no cookies, no CSRF: a source proves itself with its own key.
// Order matters: the IP limit runs first so key guessing is slowed before any key is checked.
Route::post('/v1/alerts', [AlertIngestController::class, 'store'])
    ->middleware(['throttle:alert-api-ip', 'source.key', 'throttle:alert-api-source'])
    // Laravel sorts every throttle before SubstituteBindings, which moved the per-source limit in front of
    // the key check: all callers then shared one count (finding F-10). This route binds nothing, so without
    // that middleware the order above is the order that runs.
    ->withoutMiddleware(SubstituteBindings::class)
    ->name('api.alerts.store');
