<?php

namespace App\Services;

use App\Models\MpesaCredential;
use App\Models\Shop;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class MpesaCredentialResolver
{
    public function __construct(private MpesaEncryptionService $encryption) {}

    /**
     * Resolve credential for a transaction.
     * Priority: branch → tenant → platform
     * Returns decrypted credential data array or throws.
     */
    public function resolve(?int $tenantId, ?int $branchId, string $environment = 'sandbox'): array
    {
        if (! in_array($environment, ['sandbox', 'production'], true)) {
            throw new RuntimeException('Unsupported M-Pesa environment.');
        }

        if ($branchId !== null) {
            if ($tenantId === null) {
                throw new RuntimeException('A branch M-Pesa credential requires a tenant context.');
            }
            $branch = Shop::withoutGlobalScopes()->find($branchId);
            if (! $branch || (int) $branch->tenant_id !== $tenantId) {
                throw new RuntimeException('The selected branch does not belong to this tenant.');
            }
        }

        $credential = null;
        $resolvedVia = null;

        // 1. Branch-level
        if ($branchId !== null) {
            $credential = MpesaCredential::withoutGlobalScopes()
                ->where('owner_type', 'branch')
                ->where('owner_id', $branchId)
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->where('environment', $environment)
                ->where('is_active', true)
                ->where('is_default', true)
                ->get();
            $credential = $this->onlyDefault($credential, 'branch', $tenantId, $branchId, $environment);
            if ($credential) {
                $resolvedVia = 'branch';
            }
        }

        // 2. Tenant-level
        if ($credential === null && $tenantId !== null) {
            $credential = MpesaCredential::withoutGlobalScopes()
                ->where('owner_type', 'tenant')
                ->where('owner_id', $tenantId)
                ->where('tenant_id', $tenantId)
                ->whereNull('branch_id')
                ->where('environment', $environment)
                ->where('is_active', true)
                ->where('is_default', true)
                ->get();
            $credential = $this->onlyDefault($credential, 'tenant', $tenantId, null, $environment);
            if ($credential) {
                $resolvedVia = 'tenant';
            }
        }

        // Tenant sales may not silently collect into the platform's shortcode.
        // Platform billing passes null tenant/branch IDs and still resolves its own credential.
        if ($credential === null && ($tenantId === null || (bool) config('services.mpesa.allow_platform_fallback_for_tenant_sales', false))) {
            $credential = MpesaCredential::withoutGlobalScopes()
                ->where('owner_type', 'platform')
                ->whereNull('owner_id')
                ->whereNull('tenant_id')
                ->whereNull('branch_id')
                ->where('environment', $environment)
                ->where('is_active', true)
                ->where('is_default', true)
                ->get();
            $credential = $this->onlyDefault($credential, 'platform', null, null, $environment);
            if ($credential) {
                $resolvedVia = 'platform';
            }
        }

        if ($credential === null) {
            Log::warning('MpesaCredentialResolver: no active credential found', [
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'environment' => $environment,
            ]);
            throw new RuntimeException('No active M-Pesa credential configured for this context.');
        }

        return $this->resolveCredential($credential, $resolvedVia);
    }

    /** Resolve a specific stored credential for an already-created payment attempt. */
    public function resolveCredential(
        MpesaCredential $credential,
        ?string $resolvedVia = null,
        bool $allowInactiveForExistingTransaction = false
    ): array {
        if (! $credential->is_active && ! $allowInactiveForExistingTransaction) {
            throw new RuntimeException('The M-Pesa credential for this transaction is no longer active.');
        }

        Log::info('MpesaCredentialResolver: credential resolved', [
            'credential_id' => $credential->id,
            'owner_type' => $credential->owner_type,
            'shortcode' => $credential->shortcode,
            'transaction_type' => $credential->transaction_type ?: 'CustomerPayBillOnline',
            'resolved_via' => $resolvedVia ?? $credential->owner_type,
            'environment' => $credential->environment,
        ]);

        return [
            'credential_id' => $credential->id,
            'shortcode' => $credential->shortcode,
            'passkey' => $this->encryption->decrypt($credential->passkey),
            'consumer_key' => $this->encryption->decrypt($credential->consumer_key),
            'consumer_secret' => $this->encryption->decrypt($credential->consumer_secret),
            'initiator_name' => $credential->initiator_name ? $this->encryption->decrypt($credential->initiator_name) : null,
            'security_credential' => $credential->security_credential ? $this->encryption->decrypt($credential->security_credential) : null,
            'callback_token' => $credential->callback_token,
            'environment' => $credential->environment,
            'transaction_type' => $credential->transaction_type ?: 'CustomerPayBillOnline',
            'resolved_via' => $resolvedVia ?? $credential->owner_type,
        ];
    }

    /** @param Collection<int, MpesaCredential> $credentials */
    private function onlyDefault($credentials, string $ownerType, ?int $tenantId, ?int $branchId, string $environment): ?MpesaCredential
    {
        if ($credentials->count() > 1) {
            Log::critical('Multiple default M-Pesa credentials match the same payment scope.', [
                'owner_type' => $ownerType,
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'environment' => $environment,
                'credential_ids' => $credentials->pluck('id')->all(),
            ]);
            throw new RuntimeException('Multiple default M-Pesa credentials are configured for this payment scope.');
        }

        return $credentials->first();
    }
}
