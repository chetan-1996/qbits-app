<?php

namespace App\Http\Middleware\Pmsg;

use App\Support\Pmsg\PmsgCode;
use App\Support\Pmsg\Responder;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Common request checks for all /pmsgmby endpoints:
 * - Content-Type must be application/json (PMSG-1403)
 * - X-Request-ID must be a UUID v4 (PMSG-1210), echoed on every response
 */
class RequestId
{
    private const UUID_V4 = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i';

    public function handle(Request $request, Closure $next): Response
    {
        if (!$request->isJson()) {
            return Responder::failure($request, PmsgCode::UNSUPPORTED_MEDIA);
        }

        $requestId = (string) $request->header('X-Request-ID', '');

        if ($requestId === '' || !preg_match(self::UUID_V4, $requestId)) {
            return Responder::failure($request, PmsgCode::REQUEST_ID_INVALID);
        }

        $request->attributes->set('pmsg_request_id', $requestId);

        return $next($request);
    }
}
