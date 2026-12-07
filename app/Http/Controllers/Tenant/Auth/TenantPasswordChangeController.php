<?php

namespace App\Http\Controllers\Tenant\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\View\View;

class TenantPasswordChangeController extends Controller
{
    public function show(Request $request): View
    {
        abort_unless($request->user()?->must_reset_password, 404);

        return view('tenant.auth.password-change-required');
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user?->must_reset_password, 404);

        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'confirmed', 'string', PasswordRule::min(12)->letters()->mixedCase()->numbers()->symbols()],
        ]);

        if (! Hash::check($validated['current_password'], $user->password)) {
            return back()->withErrors(['current_password' => 'The current password is incorrect.']);
        }

        $user->forceFill([
            'password' => $validated['password'],
            'must_reset_password' => false,
            'remember_token' => null,
        ])->save();
        $request->session()->regenerate();

        return redirect()->route('tenant.dashboard')->with('status', 'Password updated. You can now use your account.');
    }
}
