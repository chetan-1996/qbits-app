<?php

namespace App\Http\Middleware\Pmsg;

use App\Support\Pmsg\PmsgCode;
use App\Support\Pmsg\Responder;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Per-route minimum rate limits — Spec Section 9.1.
 * 429 PMSG-1501 with a Retry-After header when exceeded.
 *
 * Uses a dedicated cache store (default: file) so a Redis outage cannot
 * take the OEM APIs down — counters fail-open after logging.
 */
class RateLimit
{
    public function handle(Request $request, Closure $next, string $bucket): Response
    {
        $max = (int) config("pmsgmby.rate_limits.{$bucket}", 60);

        try {
            $store = Cache::store(config('pmsgmby.cache_store', 'file'));
            $key   = sprintf('pmsg:limit:%s:%s:%d', $bucket, $request->ip(), intdiv(time(), 60));

            $count = (int) $store->get($key, 0) + 1;
            $store->put($key, $count, 120); // covers the current minute window

            if ($count > $max) {
                return Responder::failure(
                    $request,
                    PmsgCode::RATE_LIMITED,
                    null,
                    [],
                    ['Retry-After' => 60 - (time() % 60)]
                );
            }
        } catch (\Throwable $e) {
            // Rate-limit store down must not 500 the API (99.5% availability SLA)
            Log::warning('PMSG rate-limit counter failed, allowing request', ['error' => $e->getMessage()]);
        }

        return $next($request);
    }
}
