<?php

namespace App\Http\Controllers\Tenant\Auth;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class TenantAuthController extends Controller
{
    /**
     * Display the tenant login form.
     */
    public function create(Request $request): View
    {
        $forceIntro = $request->boolean('intro');
        $sessionResetIntro = (bool) $request->session()->pull('login_intro_reset', false);
        $resetIntro = $forceIntro || $sessionResetIntro;
        $showIntro = $forceIntro || ! (bool) $request->session()->get('login_intro_played', false);
        $request->session()->put('login_intro_played', true);

        return view('tenant.auth.login', compact('showIntro', 'resetIntro'));
    }

    /**
     * Handle an incoming authentication request for a tenant user.
     */
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email:rfc', 'max:255'],
            'password' => ['required', 'string'],
        ]);

        $email = mb_strtolower($validated['email']);
        // Login happens before tenant middleware can establish a context. Email is
        // globally unique in the tenant-user table, so resolve the identity here,
        // then bind every subsequent request to this user's tenant.
        $user = User::withoutGlobalScopes()->where('email', $email)->first();

        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            throw ValidationException::withMessages([
                'email' => __('auth.failed'),
            ]);
        }

        if ($user->status !== 'active') {
            throw ValidationException::withMessages([
                'email' => 'Your account is inactive. Please contact your administrator.',
            ]);
        }

        // Verify tenant account is active
        $tenant = Tenant::withoutGlobalScopes()->find($user->tenant_id);
        if (! $tenant || ! $tenant->isActive()) {
            throw ValidationException::withMessages([
                'email' => 'This business account is inactive or suspended.',
            ]);
        }

        Auth::guard('web')->login($user, $request->boolean('remember'));
        $request->session()->regenerate();
        $request->session()->forget('tenant_mfa_verified_at');

        // If user is assigned to a shop, pre-set session active_shop_id
        $assignedShops = $user->shops()->withoutGlobalScopes()->where('shops.tenant_id', $user->tenant_id);
        $primaryShop = (clone $assignedShops)->wherePivot('is_primary', true)->first()
            ?? $assignedShops->first();

        if ($primaryShop) {
            $request->session()->put('active_shop_id', $primaryShop->id);
        }

        if ($user->must_reset_password) {
            return redirect()->route('tenant.password.change');
        }

        return redirect()->intended(route('tenant.dashboard'));
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->forget('tenant_mfa_verified_at');
        $request->session()->forget('login_intro_played');

        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->session()->put('login_intro_reset', true);

        return redirect()->route('tenant.login');
    }
}
