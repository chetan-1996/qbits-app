<?php

use App\Http\Controllers\Pmsg\DailyGenerationController;
use App\Http\Controllers\Pmsg\DeviceVerifyController;
use App\Http\Controllers\Pmsg\TokenController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| PM Surya Ghar National Portal — OEM APIs (Spec v1.1)
|--------------------------------------------------------------------------
| Host: https://{oem-host}/pmsgmby/v1/{resource}/{action}
| These routes are loaded at the ROOT (no /api prefix) from bootstrap/app.php.
| Middleware order: request-id → content-type → IP whitelist → rate limit
| → JWT (API 2/3 only) → controller. RequestLog is terminable.
*/
Route::prefix('pmsgmby/v1')
    ->middleware(['pmsg.request-id', 'pmsg.ip', 'pmsg.log'])
    ->group(function () {

        // API 1 — Generate Token (no auth header; rate limit 10/min)
        Route::post('/auth/token', [TokenController::class, 'issue'])
            ->middleware('pmsg.limit:token');

        // API 2 — Verify Devices (rate limit 300/min)
        Route::post('/devices/verify', [DeviceVerifyController::class, 'verify'])
            ->middleware(['pmsg.limit:verify', 'pmsg.jwt']);

        // API 3 — Daily Generation (rate limit 1000/min)
        Route::post('/generation/daily', [DailyGenerationController::class, 'daily'])
            ->middleware(['pmsg.limit:daily', 'pmsg.jwt']);
    });
