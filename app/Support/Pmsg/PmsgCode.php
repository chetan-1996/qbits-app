<?php

namespace App\Support\Pmsg;

/**
 * PMSG-xxxx application error code catalogue.
 * Spec Section 8.2 — code and HTTP status MUST match; message MAY be reworded.
 */
final class PmsgCode
{
    public const OK                  = 'PMSG-0000'; // 200 success
    public const INVALID_CREDENTIALS = 'PMSG-1101'; // 401
    public const AUTH_HEADER_MISSING = 'PMSG-1102'; // 401
    public const TOKEN_EXPIRED       = 'PMSG-1103'; // 401
    public const TIMESTAMP_WINDOW    = 'PMSG-1104'; // 401
    public const TOKEN_INVALID       = 'PMSG-1105'; // 401
    public const IP_NOT_AUTHORIZED   = 'PMSG-1106'; // 403
    public const CLIENT_DISABLED     = 'PMSG-1108'; // 403
    public const VALIDATION_FAILED   = 'PMSG-1201'; // 400
    public const FIELD_MISSING       = 'PMSG-1202'; // 400
    public const INVALID_DATE_FORMAT = 'PMSG-1203'; // 400
    public const INVALID_DATE_RANGE  = 'PMSG-1204'; // 400
    public const TOO_MANY_ITEMS      = 'PMSG-1206'; // 400
    public const MALFORMED_JSON      = 'PMSG-1207'; // 400
    public const INVALID_FIELD_VALUE = 'PMSG-1208'; // 400
    public const DUPLICATE_REQUEST   = 'PMSG-1209'; // 400
    public const REQUEST_ID_INVALID  = 'PMSG-1210'; // 400
    public const NOT_FOUND           = 'PMSG-1401'; // 404
    public const METHOD_NOT_ALLOWED  = 'PMSG-1402'; // 405
    public const UNSUPPORTED_MEDIA   = 'PMSG-1403'; // 415
    public const RATE_LIMITED        = 'PMSG-1501'; // 429
    public const SERVER_ERROR        = 'PMSG-1901'; // 500
    public const UPSTREAM_ERROR      = 'PMSG-1902'; // 502
    public const UNAVAILABLE         = 'PMSG-1903'; // 503
    public const UPSTREAM_TIMEOUT    = 'PMSG-1904'; // 504

    private const MAP = [
        self::OK                  => [200, 'Request processed successfully'],
        self::INVALID_CREDENTIALS => [401, 'Invalid client credentials'],
        self::AUTH_HEADER_MISSING => [401, 'Authorization header missing or malformed'],
        self::TOKEN_EXPIRED       => [401, 'Access token expired'],
        // self::TIMESTAMP_WINDOW    => [401, 'Request timestamp outside allowed window'],
        self::TIMESTAMP_WINDOW    => [401, 'requestTimestamp outside ±5 minutes'],
        self::TOKEN_INVALID       => [401, 'Access token invalid'],
        self::IP_NOT_AUTHORIZED   => [403, 'Source IP not authorised'],
        self::CLIENT_DISABLED     => [403, 'Client account disabled'],
        self::VALIDATION_FAILED   => [400, 'Request validation failed'],
        self::FIELD_MISSING       => [400, 'Mandatory field missing'],
        self::INVALID_DATE_FORMAT => [400, 'Invalid date format'],
        self::INVALID_DATE_RANGE  => [400, 'Invalid date range'],
        self::TOO_MANY_ITEMS      => [400, 'Too many items in request'],
        self::MALFORMED_JSON      => [400, 'Malformed JSON'],
        self::INVALID_FIELD_VALUE => [400, 'Invalid field value or type'],
        self::DUPLICATE_REQUEST   => [400, 'Duplicate request ID'],
        self::REQUEST_ID_INVALID  => [400, 'X-Request-ID missing or invalid'],
        self::NOT_FOUND           => [404, 'Endpoint not found'],
        self::METHOD_NOT_ALLOWED  => [405, 'Method not allowed'],
        self::UNSUPPORTED_MEDIA   => [415, 'Unsupported media type'],
        self::RATE_LIMITED        => [429, 'Rate limit exceeded'],
        self::SERVER_ERROR        => [500, 'Internal server error'],
        self::UPSTREAM_ERROR      => [502, 'Upstream service error'],
        self::UNAVAILABLE         => [503, 'Service temporarily unavailable'],
        self::UPSTREAM_TIMEOUT    => [504, 'Upstream timeout'],
    ];

    public static function httpStatus(string $code): int
    {
        return self::MAP[$code][0] ?? 500;
    }

    public static function message(string $code): string
    {
        return self::MAP[$code][1] ?? 'Internal server error';
    }
}
