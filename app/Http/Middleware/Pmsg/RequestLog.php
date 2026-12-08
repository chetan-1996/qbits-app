<?php

namespace App\Http\Middleware\Pmsg;

use App\Models\Pmsg\OemApiRequestLog;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Traceability logging — Spec Section 9.4.
 * Logs requestId, endpoint, HTTP status and PMSG code after every call.
 * Request bodies are never logged (no credentials/tokens — Section 3.4).
 */
class RequestLog
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        try {
            $body = json_decode($response->getContent() ?: '[]', true);

            OemApiRequestLog::create([
                'request_id'  => (string) $request->header('X-Request-ID', ''),
                'ip'          => (string) (trim((string) $request->header('X-Forwarded-For')) !== ''
                    ? trim(explode(',', (string) $request->header('X-Forwarded-For'))[0])
                    : ($request->header('CF-Connecting-IP') ?: $request->ip())),
                'method'      => $request->method(),
                'endpoint'    => '/' . ltrim($request->path(), '/'),
                'http_status' => $response->getStatusCode(),
                'code'        => is_array($body) ? ($body['code'] ?? '') : '',
            ]);
        } catch (\Throwable $e) {
            // Logging must never break the API response.
        }
    }
}
