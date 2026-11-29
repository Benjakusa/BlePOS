<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

class EnsurePlatformStepUp
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $verifiedAt = $request->session()->get('platform_step_up_at');
        if (! is_int($verifiedAt) || Carbon::createFromTimestamp($verifiedAt)->lt(now()->subMinutes(5))) {
            if ($request->isMethod('GET') || $request->isMethod('HEAD')) {
                return redirect()->guest(route('platform.step-up'));
            }

            $stepUpPath = route('platform.step-up', [], false);
            $previousUrl = url()->previous();
            $returnUrl = ($previousUrl && ! str_contains($previousUrl, $stepUpPath))
                ? $previousUrl
                : route('platform.dashboard');

            $request->session()->put('url.intended', $returnUrl);
            $request->session()->put(
                'platform_step_up_old_input',
                $request->except(['_token', '_method', 'password', 'code', 'consumer_secret', 'passkey', 'security_credential']),
            );

            return redirect()->route('platform.step-up');
        }

        return $next($request);
    }
}
