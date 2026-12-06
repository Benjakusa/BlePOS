<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Services\Etims\EtimsService;
use App\Services\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Uzapoint\Digitax\Callbacks\CallbackToken;

class EtimsSettingsController extends Controller
{
    public function edit(Request $request): View
    {
        $tenant = $this->currentTenant($request);

        return view('tenant.settings.etims', [
            'tenant' => $tenant,
            'hasApiKey' => (bool) $tenant->etims_api_key,
        ]);
    }

    public function verify(Request $request, EtimsService $etims): JsonResponse
    {
        $tenant = $this->currentTenant($request);
        $validated = $request->validate([
            'kra_pin' => ['required', 'string', 'regex:/^[PA][0-9]{9}[A-Z]$/i'],
            'branch_id' => ['required', 'string', 'max:10'],
            'digitax_business_id' => ['required', 'string', 'max:50'],
            'api_key' => ['nullable', 'string', 'max:4000'],
            'mode' => ['required', 'in:sandbox,production'],
        ]);
        $apiKey = trim((string) ($validated['api_key'] ?? '')) ?: (string) $tenant->etims_api_key;
        if ($apiKey === '') {
            return response()->json(['success' => false, 'message' => 'Paste your DigiTax API key before verifying.'], 422);
        }

        $result = $etims->verifyApiKeyDetails($apiKey, $validated['mode']);
        if (! $result['success']) {
            return response()->json(['success' => false, 'message' => $result['message'] ?? 'DigiTax could not verify this API key.'], 422);
        }

        $business = $result['business'];
        $businessPin = strtoupper((string) data_get($business, 'tax_pin', ''));
        if ($businessPin !== '' && $businessPin !== strtoupper($validated['kra_pin'])) {
            return response()->json(['success' => false, 'message' => 'The DigiTax account KRA PIN does not match the KRA PIN entered here.'], 422);
        }
        $businessId = (string) data_get($business, 'business_id', '');
        if ($businessId !== '' && ! hash_equals($businessId, $validated['digitax_business_id'])) {
            return response()->json(['success' => false, 'message' => 'The DigiTax business ID does not match the business returned by this API key.'], 422);
        }
        $businessBranchId = trim((string) data_get($business, 'branch_office_id', ''));
        if ($businessBranchId !== '' && ! hash_equals($businessBranchId, trim($validated['branch_id']))) {
            return response()->json(['success' => false, 'message' => 'The DigiTax branch ID does not match the branch returned by this API key.'], 422);
        }

        $fingerprint = $this->verificationFingerprint($validated, $apiKey);
        $request->session()->put($this->verificationSessionKey((int) $tenant->id), $fingerprint);

        return response()->json([
            'success' => true,
            'business_name' => data_get($business, 'business_name') ?? data_get($business, 'branch_office_name'),
            'business_id' => $businessId ?: $validated['digitax_business_id'],
            'message' => 'Connection verified. Save to enable eTIMS fiscalization.',
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $tenant = $this->currentTenant($request);
        if (! $request->boolean('etims_enabled')) {
            $tenant->forceFill(['etims_enabled' => false])->save();
            $request->session()->forget($this->verificationSessionKey((int) $tenant->id));

            return back()->with('success', 'eTIMS fiscalization is disabled.');
        }

        $validated = $request->validate([
            'kra_pin' => ['required', 'string', 'regex:/^[PA][0-9]{9}[A-Z]$/i'],
            'branch_id' => ['required', 'string', 'max:10'],
            'digitax_business_id' => ['required', 'string', 'max:50'],
            'api_key' => ['nullable', 'string', 'max:4000'],
            'mode' => ['required', 'in:sandbox,production'],
        ]);
        $apiKey = trim((string) ($validated['api_key'] ?? '')) ?: (string) $tenant->etims_api_key;
        $expectedFingerprint = $this->verificationFingerprint($validated, $apiKey);
        $verifiedFingerprint = (string) $request->session()->get($this->verificationSessionKey((int) $tenant->id), '');
        abort_unless($apiKey !== '' && $verifiedFingerprint !== '' && hash_equals($verifiedFingerprint, $expectedFingerprint), 422, 'Verify the current DigiTax details before saving.');

        $token = $tenant->etims_callback_token ?: CallbackToken::generate();
        $tenant->forceFill([
            'kra_pin' => strtoupper($validated['kra_pin']),
            'etims_enabled' => true,
            'etims_mode' => $validated['mode'],
            'etims_branch_id' => $validated['branch_id'],
            'etims_digitax_business_id' => $validated['digitax_business_id'],
            'etims_api_key' => $apiKey,
            'etims_callback_token' => $token,
            'etims_callback_token_hash' => CallbackToken::hash($token),
            'etims_onboarding_status' => 'active',
            'etims_activated_at' => $tenant->etims_activated_at ?? now(),
        ])->save();
        $request->session()->forget($this->verificationSessionKey((int) $tenant->id));

        return back()->with('success', 'DigiTax connection saved. New completed sales will be submitted to eTIMS in the background.');
    }

    public function disable(Request $request): RedirectResponse
    {
        $tenant = $this->currentTenant($request);
        $tenant->forceFill(['etims_enabled' => false])->save();

        return back()->with('success', 'eTIMS fiscalization is disabled. Saved credentials were retained.');
    }

    private function currentTenant(Request $request): Tenant
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);
        abort_unless($request->user()?->hasPermission('users.manage'), 403);

        return $tenant;
    }

    /** @param array<string, string> $validated */
    private function verificationFingerprint(array $validated, string $apiKey): string
    {
        return hash('sha256', json_encode([
            'kra_pin' => strtoupper($validated['kra_pin']),
            'branch_id' => $validated['branch_id'],
            'digitax_business_id' => $validated['digitax_business_id'],
            'mode' => $validated['mode'],
            'api_key' => $apiKey,
        ], JSON_THROW_ON_ERROR));
    }

    private function verificationSessionKey(int $tenantId): string
    {
        return 'etims_verified_tenant_'.$tenantId;
    }
}
