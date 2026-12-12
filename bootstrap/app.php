<?php

use App\Http\Middleware\EnforcePlatformHttps;
use App\Http\Middleware\EnforcePlatformIpAllowlist;
use App\Http\Middleware\EnforceShopIsolation;
use App\Http\Middleware\EnforceTenantIsolation;
use App\Http\Middleware\EnsureModuleEnabled;
use App\Http\Middleware\EnsurePlatformMfa;
use App\Http\Middleware\EnsurePlatformPermission;
use App\Http\Middleware\EnsurePlatformStepUp;
use App\Http\Middleware\EnsureTenantIndustry;
use App\Http\Middleware\EnsureTenantMfa;
use App\Http\Middleware\EnsureTenantPasswordChange;
use App\Http\Middleware\EnsureTenantPermission;
use App\Http\Middleware\EnsureTenantStepUp;
use App\Http\Middleware\PlatformSecurityHeaders;
use App\Http\Middleware\RecordTenantActivity;
use App\Http\Middleware\RequiresTenantContext;
use App\Http\Middleware\ResolveTenantContext;
use App\Http\Middleware\ResolveTenantForRouteBinding;
use App\Http\Middleware\StartBleposSession;
use App\Http\Middleware\TrackPlatformSession;
use App\Http\Middleware\WebSecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(replace: [
            StartSession::class => StartBleposSession::class,
        ]);
        $middleware->web(append: [
            EnforcePlatformHttps::class,
            WebSecurityHeaders::class,
        ]);
        $middleware->insertBeforeInGroup('web', SubstituteBindings::class, ResolveTenantForRouteBinding::class);
        $middleware->trustProxies(
            at: array_values(array_filter(array_map(
                'trim',
                explode(',', (string) env('TRUSTED_PROXIES', '')),
            ))),
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO
                | Request::HEADER_X_FORWARDED_PREFIX,
        );
        $middleware->redirectGuestsTo(function (Request $request) {
            if ($request->is('tenant/*') || $request->is('tenant')) {
                return route('tenant.login');
            }

            return route('platform.login');
        });
        $middleware->validateCsrfTokens(except: [
            'api/mpesa/callback/*',
        ]);

        $middleware->alias([
            'platform.mfa' => EnsurePlatformMfa::class,
            'platform.session' => TrackPlatformSession::class,
            'platform.permission' => EnsurePlatformPermission::class,
            'platform.step-up' => EnsurePlatformStepUp::class,
            'platform.headers' => PlatformSecurityHeaders::class,
            'platform.https' => EnforcePlatformHttps::class,
            'platform.ip-allowlist' => EnforcePlatformIpAllowlist::class,
            'tenant.resolve' => ResolveTenantContext::class,
            'tenant.context-required' => RequiresTenantContext::class,
            'tenant.isolate' => EnforceTenantIsolation::class,
            'tenant.activity' => RecordTenantActivity::class,
            'shop.isolate' => EnforceShopIsolation::class,
            'tenant.permission' => EnsureTenantPermission::class,
            'tenant.step-up' => EnsureTenantStepUp::class,
            'tenant.industry' => EnsureTenantIndustry::class,
            'tenant.mfa' => EnsureTenantMfa::class,
            'tenant.password-change' => EnsureTenantPasswordChange::class,
            'module.enabled' => EnsureModuleEnabled::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['api_key']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
