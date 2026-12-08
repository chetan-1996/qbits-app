<?php

namespace App\Http\Middleware\Pmsg;

use App\Support\Pmsg\PmsgCode;
use App\Support\Pmsg\Responder;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * National Portal IP whitelist — Spec Section 3.4 (PMSG-1106).
 */
class IpWhitelist
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!config('pmsgmby.enforce_ip_whitelist', true)) {
            return $next($request);
        }

        // Behind Cloudflare/proxy layers the socket IP is an edge IP; the
        // original client IP is the first X-Forwarded-For entry.
        $xff = trim((string) $request->header('X-Forwarded-For'));
        $ip = $xff !== ''
            ? trim(explode(',', $xff)[0])
            : ($request->header('CF-Connecting-IP') ?: $request->ip());

        if (!in_array($ip, config('pmsgmby.allowed_ips', []), true)) {
            Log::channel('pmsg')->warning('PMSG IP rejected', ['ip' => $ip, 'xff' => $xff]);
            return Responder::failure($request, PmsgCode::IP_NOT_AUTHORIZED);
        }

        return $next($request);
    }
}
