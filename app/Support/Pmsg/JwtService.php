<?php

namespace App\Support\Pmsg;

/**
 * Minimal HS256 JWT signer/verifier for the OEM token API (Spec Section 3.2).
 * Hand-rolled so no new composer dependency is required; the token structure
 * is internal to the OEM per the spec.
 */
final class JwtService
{
    public const ERR_MALFORMED = 'malformed';
    public const ERR_INVALID   = 'invalid';
    public const ERR_EXPIRED   = 'expired';
    public const OK            = 'ok';

    public static function issue(array $payload): string
    {
        $header  = ['alg' => 'HS256', 'typ' => 'JWT'];
        $signing = self::b64(json_encode($header)) . '.' . self::b64(json_encode($payload));
        $sig     = hash_hmac('sha256', $signing, self::secret(), true);

        return $signing . '.' . self::b64($sig);
    }

    /**
     * @return array{status:string, payload:?array}
     */
    public static function verify(string $token): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return ['status' => self::ERR_MALFORMED, 'payload' => null];
        }

        [$h, $p, $s] = $parts;
        $header  = json_decode(self::b64decode($h) ?: '', true);
        $payload = json_decode(self::b64decode($p) ?: '', true);
        $sig     = self::b64decode($s);

        if (!is_array($header) || !is_array($payload) || $sig === false
            || ($header['alg'] ?? '') !== 'HS256') {
            return ['status' => self::ERR_MALFORMED, 'payload' => null];
        }

        $expected = hash_hmac('sha256', "{$h}.{$p}", self::secret(), true);
        if (!hash_equals($expected, $sig)) {
            return ['status' => self::ERR_INVALID, 'payload' => null];
        }

        if (empty($payload['exp']) || time() >= (int) $payload['exp']) {
            return ['status' => self::ERR_EXPIRED, 'payload' => null];
        }

        return ['status' => self::OK, 'payload' => $payload];
    }

    private static function secret(): string
    {
        return (string) config('pmsgmby.jwt_secret');
    }

    private static function b64(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function b64decode(string $data): string|false
    {
        return base64_decode(strtr($data, '-_', '+/'), true);
    }
}
