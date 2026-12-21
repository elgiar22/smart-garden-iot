<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnforceProductionHttps
{
    public function handle(Request $request, Closure $next): Response
    {
        $mustEnforce = app()->isProduction()
            && (bool) config('smart_garden.security.require_https_in_production', true);

        if ($mustEnforce && ! $request->isSecure() && ! $this->isInternalHealthCheck($request)) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'message' => 'HTTPS with verified TLS is required in production.',
                    'error' => 'https_required',
                ], 426);
            }

            return redirect()->secure($request->getRequestUri(), 301);
        }

        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');

        if ($request->isSecure() && app()->isProduction()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }

    /**
     * Permit direct unproxied GET /up checks from loopback or Docker bridge gateways
     * (e.g., container healthcheck on 127.0.0.1:8000 and host loopback 127.0.0.1:18150).
     * Any proxied request (X-Forwarded-For) or public IP still requires HTTPS.
     */
    private function isInternalHealthCheck(Request $request): bool
    {
        if (! $request->is('up') || ! $request->isMethod('GET')) {
            return false;
        }

        if ($request->headers->has('X-Forwarded-For') || $request->headers->has('Forwarded')) {
            return false;
        }

        $remoteAddr = (string) ($request->server('REMOTE_ADDR') ?? '');
        if ($remoteAddr === '' || filter_var($remoteAddr, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        // True when IP is private or reserved (loopback 127.0.0.1/::1 or Docker bridge 10.x/172.16-31.x)
        return filter_var($remoteAddr, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }
}
