<?php

namespace App\Http\Middleware\Pmsg;

use App\Support\Pmsg\PmsgCode;
use App\Support\Pmsg\Responder;
use Closure;
use Illuminate\Http\Request;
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

        if (!in_array($request->ip(), config('pmsgmby.allowed_ips', []), true)) {
            return Responder::failure($request, PmsgCode::IP_NOT_AUTHORIZED);
        }

        return $next($request);
    }
}
