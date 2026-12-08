<?php

namespace App\Http\Middleware\Pmsg;

use App\Models\Pmsg\OemApiToken;
use App\Support\Pmsg\JwtService;
use App\Support\Pmsg\PmsgCode;
use App\Support\Pmsg\Responder;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bearer token verification for API 2 and API 3 — Spec Sections 3.2, 4.1.
 * 401 PMSG-1102 missing/malformed, PMSG-1103 expired, PMSG-1105 invalid/revoked.
 */
class JwtAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $header = (string) $request->header('Authorization', '');

        if (!preg_match('/^Bearer\s+(.+)$/i', $header, $m)) {
            return Responder::failure($request, PmsgCode::AUTH_HEADER_MISSING);
        }

        $result = JwtService::verify(trim($m[1]));

        if ($result['status'] === JwtService::ERR_MALFORMED || $result['status'] === JwtService::ERR_INVALID) {
            return Responder::failure($request, PmsgCode::TOKEN_INVALID);
        }

        if ($result['status'] === JwtService::ERR_EXPIRED) {
            return Responder::failure($request, PmsgCode::TOKEN_EXPIRED);
        }

        $jti = $result['payload']['jti'] ?? null;
        $issued = $jti ? OemApiToken::where('jti', $jti)->where('revoked', false)->exists() : false;

        if (!$issued) {
            return Responder::failure($request, PmsgCode::TOKEN_INVALID);
        }

        $request->attributes->set('pmsg_client_id', $result['payload']['sub'] ?? null);

        return $next($request);
    }
}
