<?php

namespace App\Http\Middleware;

use App\Enums\AlertChannel;
use App\Services\AlertIngestor;
use App\Services\AlertSourceService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * API key check for alert ingestion (FR-1: one key for one source).
 * Missing, malformed, unknown, rotated and revoked keys all get the same 401,
 * so a caller cannot tell which keys once existed. Each refusal is logged.
 */
class AuthenticateAlertSource
{
    public function __construct(private AlertSourceService $sources, private AlertIngestor $ingestor) {}

    public function handle(Request $request, Closure $next): Response
    {
        $key = (string) $request->bearerToken();
        $source = $key === '' ? null : $this->sources->findByKey($key);

        if ($source === null) {
            $this->ingestor->rejected(AlertChannel::Api, 401, 'unknown_key', [
                'key_prefix' => AlertSourceService::prefixOf($key), // never the secret part
            ]);

            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $request->attributes->set('alert_source', $source);

        return $next($request);
    }
}
