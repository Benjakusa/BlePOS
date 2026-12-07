<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Services\PlatformAuditRecorder;
use App\Services\PlatformTotp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

class StepUpController extends Controller
{
    public function create(): View
    {
        return view('platform.auth.step-up');
    }

    public function store(Request $request, PlatformTotp $totp, PlatformAuditRecorder $audit): RedirectResponse|View
    {
        $validated = $request->validate(['password' => ['required', 'string'], 'code' => ['required', 'digits:6']]);
        $user = $request->user('platform');

        if (! $user || ! Hash::check($validated['password'], $user->password) || ! $user->totp_secret || ! $totp->verify($user->totp_secret, $validated['code'])) {
            return back()->withErrors(['password' => 'The password or authenticator code is invalid.']);
        }

        $request->session()->put('platform_step_up_at', now()->timestamp);
        $audit->record($user->id, 'platform.step_up.succeeded', get_class($user), (string) $user->id);

        $pendingTenant = $request->session()->pull('platform_step_up_pending_tenant_action');
        if (is_array($pendingTenant) && is_array($pendingTenant['input'] ?? null)) {
            return view('platform.auth.continue-tenant-onboarding', [
                'fields' => $this->flattenFields($pendingTenant['input']),
                'action' => $pendingTenant['route'] === 'platform.tenants.update'
                    ? route('platform.tenants.update', $pendingTenant['tenant_id'])
                    : route('platform.tenants.store'),
                'method' => $pendingTenant['method'] === 'PUT' ? 'PUT' : 'POST',
            ]);
        }

        $oldInput = $request->session()->pull('platform_step_up_old_input', []);
        $redirect = redirect()->intended(route('platform.dashboard'));

        if (is_array($oldInput) && $oldInput !== []) {
            return $redirect
                ->withInput($oldInput)
                ->with('status', 'Identity confirmed. You can now submit your action.');
        }

        return $redirect;
    }

    /** @return list<array{name: string, value: string}> */
    private function flattenFields(array $input, string $prefix = ''): array
    {
        $fields = [];
        foreach ($input as $key => $value) {
            $name = $prefix === '' ? (string) $key : $prefix.'['.$key.']';
            if (is_array($value)) {
                array_push($fields, ...$this->flattenFields($value, $name));
            } elseif (is_scalar($value) || $value === null) {
                $fields[] = ['name' => $name, 'value' => (string) ($value ?? '')];
            }
        }

        return $fields;
    }
}
