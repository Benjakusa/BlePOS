<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\PlatformEtimsSetting;
use App\Services\Etims\EtimsService;
use App\Services\PlatformAuditRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class PlatformEtimsSettingsController extends Controller
{
    public function index(): View
    {
        $settings = PlatformEtimsSetting::query()->first();

        return view('platform.etims-settings.index', [
            'settings' => $settings,
            'hasApiKey' => (bool) $settings?->api_key,
        ]);
    }

    public function verify(Request $request, EtimsService $etims): JsonResponse
    {
        $validated = $request->validate([
            'kra_pin' => ['required', 'string', 'regex:/^[PA][0-9]{9}[A-Z]$/i'],
            'branch_id' => ['required', 'string', 'max:10'],
            'digitax_business_id' => ['required', 'string', 'max:50'],
            'api_key' => ['nullable', 'string', 'max:4000'],
            'mode' => ['required', 'in:sandbox,production'],
        ]);

        $settings = PlatformEtimsSetting::query()->first();
        $apiKey = trim((string) ($validated['api_key'] ?? '')) ?: (string) $settings?->api_key;
        if ($apiKey === '') {
            return response()->json(['success' => false, 'message' => 'Enter the platform DigiTax API key before verifying.'], 422);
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

        $actor = $request->user('platform');
        $request->session()->put($this->verificationSessionKey((int) $actor->id), $this->verificationFingerprint($validated, $apiKey));

        return response()->json([
            'success' => true,
            'business_name' => data_get($business, 'business_name') ?? data_get($business, 'branch_office_name'),
            'business_id' => $businessId ?: $validated['digitax_business_id'],
            'message' => 'Connection verified. Save to store the platform eTIMS credentials.',
        ]);
    }

    public function update(Request $request, PlatformAuditRecorder $audit): RedirectResponse
    {
        $actor = $request->user('platform');
        $settings = PlatformEtimsSetting::query()->first();

        if (! $request->boolean('etims_enabled')) {
            DB::transaction(function () use ($settings, $actor, $audit): void {
                $settings ??= new PlatformEtimsSetting();
                $settings->etims_enabled = false;
                $settings->updated_by_user_id = $actor->id;
                $settings->save();
                $audit->record($actor->id, 'platform.etims.credentials.disabled', PlatformEtimsSetting::class, (string) $settings->id, [
                    'etims_enabled' => false,
                ]);
            });
            $request->session()->forget($this->verificationSessionKey((int) $actor->id));

            return back()->with('success', 'Platform eTIMS credentials are disabled. The saved key was retained.');
        }

        $validated = $request->validate([
            'kra_pin' => ['required', 'string', 'regex:/^[PA][0-9]{9}[A-Z]$/i'],
            'branch_id' => ['required', 'string', 'max:10'],
            'digitax_business_id' => ['required', 'string', 'max:50'],
            'api_key' => ['nullable', 'string', 'max:4000'],
            'mode' => ['required', 'in:sandbox,production'],
        ]);
        $apiKey = trim((string) ($validated['api_key'] ?? '')) ?: (string) $settings?->api_key;
        $expectedFingerprint = $apiKey !== '' ? $this->verificationFingerprint($validated, $apiKey) : '';
        $verifiedFingerprint = (string) $request->session()->get($this->verificationSessionKey((int) $actor->id), '');
        abort_unless($apiKey !== '' && $verifiedFingerprint !== '' && hash_equals($verifiedFingerprint, $expectedFingerprint), 422, 'Verify the current platform DigiTax details before saving.');

        DB::transaction(function () use ($validated, $apiKey, $actor, $audit): void {
            $settings = PlatformEtimsSetting::query()->lockForUpdate()->first() ?? new PlatformEtimsSetting();
            $settings->fill([
                'kra_pin' => strtoupper($validated['kra_pin']),
                'etims_enabled' => true,
                'mode' => $validated['mode'],
                'branch_id' => trim($validated['branch_id']),
                'digitax_business_id' => trim($validated['digitax_business_id']),
                'api_key' => $apiKey,
                'verified_at' => now(),
                'updated_by_user_id' => $actor->id,
            ])->save();

            $audit->record($actor->id, 'platform.etims.credentials.updated', PlatformEtimsSetting::class, (string) $settings->id, [
                'etims_enabled' => true,
                'mode' => $settings->mode,
                'verified_at' => $settings->verified_at?->toIso8601String(),
                'has_api_key' => true,
            ]);
        });

        $request->session()->forget($this->verificationSessionKey((int) $actor->id));

        return back()->with('success', 'Platform eTIMS credentials saved securely. DigiTax endpoints are managed by the backend.');
    }

    /** @param array<string, string> $validated */
    private function verificationFingerprint(array $validated, string $apiKey): string
    {
        return hash('sha256', json_encode([
            'kra_pin' => strtoupper($validated['kra_pin']),
            'branch_id' => trim($validated['branch_id']),
            'digitax_business_id' => trim($validated['digitax_business_id']),
            'mode' => $validated['mode'],
            'api_key' => $apiKey,
        ], JSON_THROW_ON_ERROR));
    }

    private function verificationSessionKey(int $platformUserId): string
    {
        return 'etims_verified_platform_user_'.$platformUserId;
    }
}
