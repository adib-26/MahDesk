<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Laravel\Horizon\Horizon;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets the Horizon dashboard run under the app's Content-Security-Policy.
 *
 * Horizon inlines its script and styles, so they get this request's nonce.
 * Its Vue build compiles templates in the browser, which needs 'unsafe-eval'.
 * That exception applies to Horizon's routes only, and HorizonServiceProvider
 * limits those to platform administrators.
 */
class AllowHorizonDashboard
{
    public function handle(Request $request, Closure $next): Response
    {
        Horizon::cspNonce(Vite::cspNonce());

        $request->attributes->set(SecurityHeaders::EXTRA_SOURCES, [
            'script-src' => ["'unsafe-eval'"],
        ]);

        return $next($request);
    }
}
