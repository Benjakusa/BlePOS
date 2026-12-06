<?php

namespace App\Services\Etims;

use App\Models\Tenant;
use App\Models\PlatformEtimsSetting;
use Throwable;
use Uzapoint\Digitax\Contracts\CredentialResolver;
use Uzapoint\Digitax\Support\DigitaxCredentials;

class TenantDigitaxCredentialResolver implements CredentialResolver
{
    public function resolve(int|string $businessId): ?DigitaxCredentials
    {
        if ((string) $businessId === 'platform') {
            $settings = PlatformEtimsSetting::query()->first();
            if (! $settings?->etims_enabled || ! $settings->api_key || ! $settings->digitax_business_id) {
                return null;
            }

            return new DigitaxCredentials(
                businessId: 'platform',
                apiKey: $settings->api_key,
                environment: $settings->mode === 'production' ? 'live' : 'test',
                digitaxBusinessId: $settings->digitax_business_id,
                modules: ['sales' => true],
            );
        }

        $tenant = Tenant::query()->find($businessId);
        if (! $tenant || ! $tenant->etims_enabled || ! $tenant->etims_digitax_business_id) {
            return null;
        }

        try {
            return new DigitaxCredentials(
                businessId: (string) $tenant->id,
                apiKey: $tenant->etims_api_key,
                environment: $tenant->etims_mode === 'production' ? 'live' : 'test',
                digitaxBusinessId: $tenant->etims_digitax_business_id,
                modules: ['sales' => true],
                callbackUrl: $tenant->etims_callback_token
                    ? route('digitax.callback', ['token' => $tenant->etims_callback_token])
                    : null,
            );
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }
}
