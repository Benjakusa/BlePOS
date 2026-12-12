<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

class EnsureTenantStepUp
{
    /**
     * Require recent identity confirmation before sensitive tenant mutations.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user) {
            return $next($request);
        }

        if ($request->routeIs('tenant.step-up*')) {
            return $next($request);
        }

        $verifiedAt = $request->session()->get('tenant_step_up_at');
        if (! is_int($verifiedAt) || Carbon::createFromTimestamp($verifiedAt)->lt(now()->subMinutes(5))) {
            if ($request->isMethod('GET') || $request->isMethod('HEAD')) {
                return redirect()->guest(route('tenant.step-up'));
            }

            $stepUpPath = route('tenant.step-up', [], false);
            $previousUrl = url()->previous();
            $returnUrl = ($previousUrl && ! str_contains($previousUrl, $stepUpPath))
                ? $previousUrl
                : route('tenant.dashboard');

            $request->session()->put('url.intended', $returnUrl);
            $request->session()->put(
                'tenant_step_up_old_input',
                $request->except(['_token', '_method', 'password', 'code', 'api_key', 'consumer_secret', 'passkey', 'security_credential']),
            );

            return redirect()->route('tenant.step-up');
        }

        return $next($request);
    }
}
