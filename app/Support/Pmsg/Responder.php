<?php

namespace App\Support\Pmsg;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Standard PMSG response envelope (Spec Section 4.3).
 * Every response — success or failure — uses the same shape and
 * echoes the caller's X-Request-ID in both the body and the header.
 */
final class Responder
{
    public static function success(Request $request, array $data, string $message = 'Request processed successfully'): JsonResponse
    {
        return self::respond($request, PmsgCode::OK, $message, $data, []);
    }

    public static function failure(
        Request $request,
        string $code,
        ?string $message = null,
        array $errors = [],
        array $headers = []
    ): JsonResponse {
        return self::respond($request, $code, $message ?? PmsgCode::message($code), null, $errors, $headers);
    }

    private static function respond(
        Request $request,
        string $code,
        string $message,
        ?array $data,
        array $errors,
        array $headers = []
    ): JsonResponse {
        $requestId = $request->attributes->get('pmsg_request_id')
            ?? (string) $request->header('X-Request-ID', '');

        $body = [
            'status'    => $code === PmsgCode::OK ? 'SUCCESS' : 'FAILURE',
            'code'      => $code,
            'message'   => $message,
            'requestId' => $requestId,
            'timestamp' => Carbon::now('Asia/Kolkata')->format('Y-m-d\TH:i:s+05:30'),
            'data'      => $data,
            'errors'    => $errors,
        ];

        return response()->json($body, PmsgCode::httpStatus($code))
            ->header('X-Request-ID', $requestId)
            ->withHeaders($headers);
    }
}
