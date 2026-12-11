<?php

namespace App\Console\Commands;

use App\Models\PlatformSecurityEvent;
use App\Models\PlatformUser;
use App\Services\PlatformAuditRecorder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

#[Signature('platform:recover-superadmin')]
#[Description('Rotate an existing platform Super Administrator login through an audited server prompt.')]
class RecoverPlatformSuperadmin extends Command
{
    public function handle(PlatformAuditRecorder $audit): int
    {
        $currentEmail = mb_strtolower(text('Current Super Administrator email', validate: function (string $value): ?string {
            $validator = Validator::make(['email' => $value], ['email' => ['required', 'email:rfc', 'max:255']]);

            return $validator->fails() ? $validator->errors()->first('email') : null;
        }));

        $newEmail = mb_strtolower(text('New login email', default: $currentEmail, validate: function (string $value) use ($currentEmail): ?string {
            $validator = Validator::make(['email' => $value], ['email' => ['required', 'email:rfc', 'max:255']]);
            if ($validator->fails()) {
                return $validator->errors()->first('email');
            }

            return $value !== $currentEmail && PlatformUser::query()->where('email', $value)->exists()
                ? 'That email address is already assigned to a platform account.'
                : null;
        }));

        $reason = text('Recovery reason', validate: fn (string $value): ?string => mb_strlen(trim($value)) < 8
            ? 'Provide a recovery reason of at least 8 characters.'
            : null);

        $secret = password('Set a unique password (minimum 14 characters)', validate: function (string $value): ?string {
            $validator = Validator::make(['password' => $value], [
                'password' => ['required', Password::min(14)->letters()->mixedCase()->numbers()->symbols()],
            ]);

            return $validator->fails() ? $validator->errors()->first('password') : null;
        });

        $recovered = DB::transaction(function () use ($currentEmail, $newEmail, $reason, $secret, $audit): bool {
            $user = PlatformUser::query()
                ->where('email', $currentEmail)
                ->whereHas('roles', fn ($query) => $query->where('slug', 'super-administrator'))
                ->lockForUpdate()
                ->first();

            if (! $user || $user->status !== 'active') {
                return false;
            }

            if ($newEmail !== $currentEmail && PlatformUser::query()->where('email', $newEmail)->exists()) {
                return false;
            }

            $oldEmail = $user->email;
            $user->forceFill([
                'email' => $newEmail,
                'password' => $secret,
                'must_reset_password' => true,
                'failed_login_attempts' => 0,
                'locked_until' => null,
                'remember_token' => Str::random(60),
            ])->save();

            $sessions = $user->sessions()->whereNull('revoked_at')->get();
            if (config('session.driver') === 'database' && Schema::hasTable(config('session.table', 'sessions'))) {
                foreach ($sessions as $session) {
                    DB::table(config('session.table', 'sessions'))->where('id', $session->session_identifier)->delete();
                }
            }
            $user->sessions()->whereNull('revoked_at')->update(['revoked_at' => now()]);

            PlatformSecurityEvent::query()->create([
                'platform_user_id' => $user->id,
                'event_type' => 'platform.superadmin.recovered',
                'severity' => 'warning',
                'metadata' => ['email' => $newEmail],
                'occurred_at' => now(),
            ]);
            $audit->record(null, 'platform.superadmin.recovered', PlatformUser::class, (string) $user->id, [
                'old_email' => $oldEmail,
                'new_email' => $newEmail,
                'reason' => $reason,
                'sessions_revoked' => $sessions->count(),
                'must_reset_password' => true,
            ]);

            return true;
        });

        if (! $recovered) {
            $this->components->error('No active Super Administrator matched that email, or the new email is already assigned. No login was changed.');

            return self::FAILURE;
        }

        $this->components->info('Super Administrator login recovered. The temporary password must be changed at next sign-in, and MFA remains required.');

        return self::SUCCESS;
    }
}
