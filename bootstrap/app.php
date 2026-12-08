<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            // PM Surya Ghar OEM APIs live at the root: /pmsgmby/v1/*
            Route::group([], function () {
                require base_path('routes/pmsgmby.php');
            });
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
        $middleware->alias([
            'admin.auth' => \App\Http\Middleware\AdminAuth::class,
            'ota.auth' => \App\Http\Middleware\OtaAuth::class,
            'pmsg.request-id' => \App\Http\Middleware\Pmsg\RequestId::class,
            'pmsg.ip' => \App\Http\Middleware\Pmsg\IpWhitelist::class,
            'pmsg.jwt' => \App\Http\Middleware\Pmsg\JwtAuth::class,
            'pmsg.limit' => \App\Http\Middleware\Pmsg\RateLimit::class,
            'pmsg.log' => \App\Http\Middleware\Pmsg\RequestLog::class,
        ]);
       // Define the API middleware group
        $middleware->group('api', [
            \Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class,
           // 'throttle:api',
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // PMSG envelope for framework-level errors — Spec Section 8.
        // Scoped strictly to /pmsgmby/* so existing API behaviour is untouched.
        $isPmsg = fn ($request) => $request->is('pmsgmby/*');

        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException $e, $request) use ($isPmsg) {
            if ($isPmsg($request)) {
                return \App\Support\Pmsg\Responder::failure($request, \App\Support\Pmsg\PmsgCode::NOT_FOUND);
            }
        });

        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException $e, $request) use ($isPmsg) {
            if ($isPmsg($request)) {
                return \App\Support\Pmsg\Responder::failure($request, \App\Support\Pmsg\PmsgCode::METHOD_NOT_ALLOWED);
            }
        });

        $exceptions->render(function (\Throwable $e, $request) use ($isPmsg) {
            if (!$isPmsg($request)) {
                return null;
            }

            if ($e instanceof \Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException) {
                return \App\Support\Pmsg\Responder::failure(
                    $request,
                    \App\Support\Pmsg\PmsgCode::UNAVAILABLE,
                    null,
                    [],
                    ['Retry-After' => $e->getHeaders()['Retry-After'] ?? 60]
                );
            }

            \Illuminate\Support\Facades\Log::error('PMSG unhandled error', [
                'path'  => $request->path(),
                'error' => $e->getMessage(),
            ]);

            // Never expose internals — Spec Section 8.2
            return \App\Support\Pmsg\Responder::failure($request, \App\Support\Pmsg\PmsgCode::SERVER_ERROR);
        });
    })->create();
