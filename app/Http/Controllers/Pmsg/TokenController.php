<?php

namespace App\Http\Controllers\Pmsg;

use App\Models\Pmsg\OemApiClient;
use App\Models\Pmsg\OemApiToken;
use App\Support\Pmsg\JwtService;
use App\Support\Pmsg\PmsgCode;
use App\Support\Pmsg\Responder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * API 1 — Generate Token (Spec Section 5).
 * POST /pmsgmby/v1/auth/token
 */
class TokenController extends PmsgBaseController
{
    public function issue(Request $request): JsonResponse
    {
        if ($this->isMalformedBody($request)) {
            return Responder::failure($request, PmsgCode::MALFORMED_JSON);
        }

        $body = $this->decodedBody($request);

        // Mandatory fields — PMSG-1202 (requestTimestamp handled below with PMSG-1104)
        $missing = [];
        foreach (['clientId', 'clientSecret'] as $field) {
            if (!isset($body[$field]) || $body[$field] === '') {
                $missing[] = ['field' => $field, 'code' => PmsgCode::FIELD_MISSING, 'message' => "{$field} field is required"];
            }
        }
        if ($missing) {
            return Responder::failure($request, PmsgCode::FIELD_MISSING, null, $missing);
        }

        // Replay protection: X-Request-ID must not repeat within 5 minutes — PMSG-1209
        try {
            $dedupeKey = 'pmsg:reqid:' . $request->attributes->get('pmsg_request_id');
            $seen = !Cache::store(config('pmsgmby.cache_store', 'file'))
                ->add($dedupeKey, 1, config('pmsgmby.request_id_dedupe_seconds', 300));
        } catch (\Throwable $e) {
            $seen = false; // cache outage must not block the token API
            Log::warning('PMSG request-id dedupe failed', ['error' => $e->getMessage()]);
        }
        if ($seen) {
            return Responder::failure($request, PmsgCode::DUPLICATE_REQUEST);
        }

        // requestTimestamp within ±5 minutes — PMSG-1104
        $ts = isset($body['requestTimestamp']) ? strtotime((string) $body['requestTimestamp']) : false;
        if ($ts === false) {
            return Responder::failure($request, PmsgCode::TIMESTAMP_WINDOW, 'requestTimestamp field is required');
        }
        if (abs(time() - $ts) > 300) {
            return Responder::failure($request, PmsgCode::TIMESTAMP_WINDOW);
        }

        $client = OemApiClient::where('client_id', $body['clientId'])->first();

        // Never reveal whether clientId or clientSecret was wrong — PMSG-1101
        if (!$client || !$client->secretMatches((string) $body['clientSecret'])) {
            return Responder::failure($request, PmsgCode::INVALID_CREDENTIALS);
        }

        if ($client->status !== 'active') {
            return Responder::failure($request, PmsgCode::CLIENT_DISABLED);
        }

        $issuedAt  = Carbon::now('Asia/Kolkata');
        $expiresIn = (int) config('pmsgmby.token_ttl', 86400);
        $jti       = (string) Str::uuid();

        $token = JwtService::issue([
            'iss' => 'qbits-pmsgmby',
            'sub' => $client->client_id,
            'jti' => $jti,
            'iat' => $issuedAt->getTimestamp(),
            'exp' => $issuedAt->getTimestamp() + $expiresIn,
        ]);

        OemApiToken::create([
            'jti'               => $jti,
            'oem_api_client_id' => $client->id,
            'issued_at'         => $issuedAt,
            'expires_at'        => $issuedAt->copy()->addSeconds($expiresIn),
        ]);

        return Responder::success($request, [
            'accessToken' => $token,
            'tokenType'   => 'Bearer',
            'expiresIn'   => $expiresIn,
            'issuedAt'    => $issuedAt->format('Y-m-d\TH:i:s+05:30'),
        ], 'Token generated successfully');
    }
}
