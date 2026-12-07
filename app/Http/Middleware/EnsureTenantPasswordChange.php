<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTenantPasswordChange
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->must_reset_password
            && ! $request->routeIs('tenant.password.change', 'tenant.password.change.store')) {
            return redirect()->route('tenant.password.change');
        }

        return $next($request);
    }
}
