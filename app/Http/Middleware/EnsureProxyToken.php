<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Defense-in-depth for the public Funnel endpoint.
 *
 * The public Tailscale Funnel URL only reaches the local gate proxy
 * (scripts/gips-funnel-gate.mjs), which accepts only `/api/v1/*` and
 * `/sanctum/csrf-cookie` and requires the shared `X-GIPS-Proxy-Token` header
 * that the Next.js proxy adds on the server. This middleware enforces the same
 * rule again inside Laravel so that a misconfigured/bypassed gate cannot reach
 * the API or mint a CSRF cookie without the secret.
 *
 * `/api/v1/health` is exempt so liveness checks work without the secret.
 * Every other `/api/*` request and `/sanctum/csrf-cookie` without a matching
 * header is rejected with 403. The secret is compared in constant time; it is
 * never logged.
 */
class EnsureProxyToken
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->isProtected($request)) {
            return $next($request);
        }

        $expected = (string) config('gips.proxy_secret', '');
        $provided = $request->header('X-GIPS-Proxy-Token', '');

        if ($expected === '' || ! is_string($provided) || ! hash_equals($expected, $provided)) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        return $next($request);
    }

    private function isProtected(Request $request): bool
    {
        $path = trim($request->path(), '/');

        if ($path === 'api/v1/health') {
            return false;
        }

        return $path === 'api'
            || str_starts_with($path, 'api/')
            || $path === 'sanctum/csrf-cookie';
    }
}
