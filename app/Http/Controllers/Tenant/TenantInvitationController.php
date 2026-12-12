<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\View\View;

class TenantInvitationController extends Controller
{
    public function show(Request $request, string $token): View
    {
        return view('tenant.auth.invitation', ['token' => $token, 'email' => $request->query('email')]);
    }

    public function accept(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email:rfc', 'max:255'],
            'password' => ['required', 'confirmed', 'string', PasswordRule::min(10)],
        ]);

        $status = Password::broker('users')->reset($validated, function (User $user, string $password): void {
            $user->forceFill(['password' => Hash::make($password), 'email_verified_at' => now()])->save();
            event(new PasswordReset($user));
        });

        if ($status !== Password::PASSWORD_RESET) {
            return back()->withErrors(['email' => 'This invitation is invalid, expired, or already used.']);
        }

        return redirect()->route('tenant.login')->with('status', 'Password set. You can now sign in to sangoPOS.');
    }
}
