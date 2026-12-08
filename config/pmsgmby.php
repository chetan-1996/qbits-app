<?php

/*
|--------------------------------------------------------------------------
| PM Surya Ghar (PMSGMBY) OEM API configuration
|--------------------------------------------------------------------------
| MNRE National Portal calls the three /pmsgmby/v1/* endpoints hosted here.
| See: Inverter_OEM_API_Specification_v1.1
*/
return [

    /*
    | National Portal IPs that must be whitelisted (Section 3.4).
    | Extra IPs can be appended via env, comma separated (e.g. for local UAT).
    */
    'allowed_ips' => array_filter(array_merge(
        [
            '43.205.168.112',   // UAT
            '13.232.73.132',    // Production
            '175.100.144.138',  // Avion Software Technologies (testing/support)
            '3.108.93.60',      // own UAT server (AWS static IP)
            '110.226.115.16',   // office testing IP
        ],
        explode(',', env('PMSG_ALLOWED_IPS', ''))
    )),

    /*
    | Enforce IP whitelist. Keep true for UAT/Production conformance.
    | Set PMSG_IP_WHITELIST=false only for local development.
    */
    'enforce_ip_whitelist' => env('PMSG_IP_WHITELIST', true),

    /*
    | HS256 signing key for the OEM JWT (Section 3.2). Falls back to APP_KEY.
    | Set a dedicated random value in .env: PMSG_JWT_SECRET=...
    */
    'jwt_secret' => env('PMSG_JWT_SECRET') ?: env('APP_KEY'),

    /*
    | Token validity — MUST be exactly 24 hours per spec (Section 3.2).
    */
    'token_ttl' => 86400,

    /*
    | Replay protection window for X-Request-ID on the token API (Section 3.3).
    */
    'request_id_dedupe_seconds' => 300,

    /*
    | Cache store used for rate limiting + request-id dedupe.
    | Kept off Redis by default so a Redis outage cannot 500 the APIs.
    */
    'cache_store' => env('PMSG_CACHE_STORE', 'file'),

    /*
    | Per-route minimum rate limits the OEM must allow (Section 9.1).
    */
    'rate_limits' => [
        'token'  => 10,    // per minute
        'verify' => 300,
        'daily'  => 1000,
    ],

    /*
    | Maximum serials per request (Sections 6, 7).
    */
    'max_verify_serials' => 5000,
    'max_daily_serials'  => 1000,

    /*
    | Request log retention (Section 9.4).
    */
    'log_retention_days' => 90,
];
