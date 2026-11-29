<?php

namespace App\Http\Controllers\Tenant\Auth;

use App\Http\Controllers\Controller;
use App\Services\PlatformTotp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

class TenantStepUpController extends Controller
{
    public function create(Request $request): View
    {
        $user = $request->user();

        return view('tenant.auth.step-up', [
            'hasTotp' => (bool) ($user?->totp_secret && $user?->mfa_confirmed_at),
        ]);
    }

    public function store(Request $request, PlatformTotp $totp): RedirectResponse
    {
        $user = $request->user();
        $requiresTotp = (bool) ($user?->totp_secret && $user?->mfa_confirmed_at);

        $validated = $request->validate([
            'password' => ['required', 'string'],
            'code' => $requiresTotp ? ['required', 'digits:6'] : ['nullable', 'digits:6'],
        ]);

        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            return back()->withErrors(['password' => 'The password or authenticator code is invalid.']);
        }

        if ($requiresTotp && ! $totp->verify($user->totp_secret, (string) ($validated['code'] ?? ''))) {
            return back()->withErrors(['password' => 'The password or authenticator code is invalid.']);
        }

        $request->session()->put('tenant_step_up_at', now()->timestamp);

        $oldInput = $request->session()->pull('tenant_step_up_old_input', []);
        $redirect = redirect()->intended(route('tenant.dashboard'));

        if (is_array($oldInput) && $oldInput !== []) {
            return $redirect
                ->withInput($oldInput)
                ->with('status', 'Identity confirmed. You can now submit your action.');
        }

        return $redirect;
    }
}
