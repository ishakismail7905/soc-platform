<?php

namespace App\Http\Middleware;

use App\Enums\AlertChannel;
use App\Models\AlertSource;
use App\Services\AlertIngestor;
use App\Services\AlertSourceService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * API key check for alert ingestion (FR-1: one key for one source).
 * Missing, malformed, unknown, rotated and revoked keys all get the same 401,
 * so a caller cannot tell which keys once existed. Refusals are logged, see logRefusal.
 */
class AuthenticateAlertSource
{
    public function __construct(private AlertSourceService $sources, private AlertIngestor $ingestor) {}

    public function handle(Request $request, Closure $next): Response
    {
        $key = (string) $request->bearerToken();
        $source = $key === '' ? null : $this->sources->findByKey($key);

        if ($source === null) {
            $this->logRefusal($request, AlertSourceService::prefixOf($key)); // never the secret part

            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $request->attributes->set('alert_source', $source);

        return $next($request);
    }

    /**
     * The 1st, 10th, 100th, ... refusal per address within an hour, with the count. The activity log can
     * never be cleaned up, so a flood of made-up keys must not be able to fill it (Sprint 2 M-5).
     * A key that really belonged to a source has a count of its own, so it is not lost in the noise.
     */
    private function logRefusal(Request $request, ?string $prefix): void
    {
        $known = $prefix !== null && AlertSource::where('key_prefix', $prefix)->exists();
        $counter = 'alert-api-401:'.$request->ip().($known ? ':'.$prefix : '');
        Cache::add($counter, 0, 3600);
        $attempts = (int) Cache::increment($counter);

        if (preg_match('/^10*$/', (string) $attempts)) {
            $this->ingestor->rejected(AlertChannel::Api, 401, 'unknown_key', [
                'key_prefix' => $prefix,
                'attempts' => $attempts > 1 ? $attempts : null,
            ]);
        }
    }
}
