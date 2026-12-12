<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnforcePlatformHttps
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // TLS commonly terminates at the hosting proxy, leaving the connection
        // from the proxy to PHP as HTTP. Laravel only trusts forwarded headers
        // from configured proxy IPs, so account for the proxy's public scheme
        // here as well to avoid redirecting HTTPS requests back to themselves.
        $forwardedProto = strtolower(trim(explode(',', (string) $request->header('X-Forwarded-Proto', ''))[0]));
        $isSecure = $request->isSecure() || $forwardedProto === 'https';

        if (config('platform.security.force_https') && ! $isSecure) {
            return redirect()->secure($request->getRequestUri())->setStatusCode(Response::HTTP_PERMANENTLY_REDIRECT);
        }

        return $next($request);
    }
}
