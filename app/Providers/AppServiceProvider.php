<?php

namespace App\Providers;

use App\Database\Connectors\PostgresConnector;
use App\Models\PrintJob;
use App\Policies\PrintJobPolicy;
use App\Services\Etims\DigitaxRetryAfterState;
use App\Services\Etims\PacedDigitaxManager;
use App\Services\MpesaCredentialResolver;
use App\Services\MpesaEncryptionService;
use App\Services\ProductionConfiguration;
use App\Support\ResilientVite;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Vite;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Uzapoint\Digitax\Contracts\CredentialResolver;
use Uzapoint\Digitax\DigitaxManager;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind('db.connector.pgsql', PostgresConnector::class);
        $this->app->singleton(MpesaEncryptionService::class);
        $this->app->singleton(MpesaCredentialResolver::class);
        $this->app->singleton(DigitaxRetryAfterState::class);
        $this->app->bind(DigitaxManager::class, fn ($app) => new PacedDigitaxManager(
            $app->make(CredentialResolver::class),
            $app->make(HttpFactory::class),
            $app['config']->get('digitax', []),
            $app->make(DigitaxRetryAfterState::class),
        ));
        $this->app->singleton(Vite::class, ResilientVite::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $command = \\Illuminate\\Console\\Application::getArtisan()->getCommandName();
            if ($command === 'package:discover') {
                return;
            }
        }
        Gate::policy(PrintJob::class, PrintJobPolicy::class);
        if (app()->isProduction()) {
            $problems = app(ProductionConfiguration::class)->violations();
            $viteManifestPath = public_path('build/manifest.json');
            $viteManifest = is_file($viteManifestPath)
                ? json_decode((string) file_get_contents($viteManifestPath), true)
                : null;
            foreach (['resources/css/app.css', 'resources/js/app.js'] as $entrypoint) {
                $compiledFile = is_array($viteManifest) ? data_get($viteManifest, $entrypoint.'.file') : null;

                if (! is_string($compiledFile) || ! is_file(public_path('build/'.$compiledFile))) {
                    $problems[] = 'the Vite production build is missing or incomplete; run npm run build before deployment';
                    break;
                }
            }
            if ($problems !== []) {
                throw new \RuntimeException('Unsafe production configuration: '.implode('; ', $problems).'.');
            }
        }

        RateLimiter::for('platform-login', function (Request $request): array {
            $account = Str::lower($request->string('email')->toString());

            return [
                Limit::perMinute(30)->by('platform-login-ip:'.$request->ip()),
                Limit::perMinute(8)->by('platform-login-account:'.$account),
            ];
        });
        RateLimiter::for('platform-password-reset', function (Request $request): array {
            $account = Str::lower($request->string('email')->toString());

            return [
                Limit::perMinute(20)->by('platform-password-reset-ip:'.$request->ip()),
                Limit::perMinute(5)->by('platform-password-reset-account:'.$account),
            ];
        });
        RateLimiter::for('platform-mfa', function (Request $request): array {
            $userId = $request->user('platform')?->getAuthIdentifier() ?? 'anonymous';

            return [
                Limit::perMinute(30)->by('platform-mfa-ip:'.$request->ip()),
                Limit::perMinute(6)->by('platform-mfa-user:'.$userId),
            ];
        });
        RateLimiter::for('platform-step-up', function (Request $request): array {
            $userId = $request->user('platform')?->getAuthIdentifier() ?? 'anonymous';

            return [
                Limit::perMinute(30)->by('platform-step-up-ip:'.$request->ip()),
                Limit::perMinute(5)->by('platform-step-up-user:'.$userId),
            ];
        });
        RateLimiter::for('tenant-step-up', function (Request $request): array {
            $userId = $request->user()?->getAuthIdentifier() ?? 'anonymous';

            return [
                Limit::perMinute(30)->by('tenant-step-up-ip:'.$request->ip()),
                Limit::perMinute(5)->by('tenant-step-up-user:'.$userId),
            ];
        });
        RateLimiter::for('mpesa-callback', function (Request $request): array {
            $token = (string) $request->route('token', 'missing');

            return [
                Limit::perMinute(30)->by('mpesa-callback-token:'.hash('sha256', $token)),
                Limit::perMinute(120)->by('mpesa-callback-ip:'.$request->ip()),
            ];
        });
        RateLimiter::for('mpesa-stk', function (Request $request): array {
            $userId = $request->user()?->getAuthIdentifier() ?? 'anonymous';
            $shopId = (string) ($request->input('shop_id') ?? $request->session()->get('active_shop_id', 'unknown'));
            $phone = preg_replace('/\D+/', '', (string) $request->input('phone_number', ''));

            return [
                Limit::perMinute(5)->by('mpesa-stk-user:'.$userId),
                Limit::perMinute(20)->by('mpesa-stk-shop:'.$shopId),
                Limit::perMinute(3)->by('mpesa-stk-phone:'.hash('sha256', $phone)),
            ];
        });
    }
}
