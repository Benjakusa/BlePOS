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

use function Laravel\Prompts\text;

#[Signature('platform:recover-superadmin-mfa')]
#[Description('Reset an existing platform Super Administrator MFA enrollment through an audited server prompt.')]
class RecoverPlatformSuperadminMfa extends Command
{
    public function handle(PlatformAuditRecorder $audit): int
    {
        $email = mb_strtolower(text('Super Administrator email', validate: function (string $value): ?string {
            $validator = Validator::make(['email' => $value], ['email' => ['required', 'email:rfc', 'max:255']]);

            return $validator->fails() ? $validator->errors()->first('email') : null;
        }));
        $reason = text('Recovery reason', validate: fn (string $value): ?string => mb_strlen(trim($value)) < 8
            ? 'Provide a recovery reason of at least 8 characters.'
            : null);

        $reset = DB::transaction(function () use ($email, $reason, $audit): array|false {
            $user = PlatformUser::query()
                ->where('email', $email)
                ->whereHas('roles', fn ($query) => $query->where('slug', 'super-administrator'))
                ->lockForUpdate()
                ->first();

            if (! $user || $user->status !== 'active') {
                return false;
            }

            $sessions = $user->sessions()->whereNull('revoked_at')->get();
            if (config('session.driver') === 'database' && Schema::hasTable(config('session.table', 'sessions'))) {
                foreach ($sessions as $session) {
                    DB::table(config('session.table', 'sessions'))->where('id', $session->session_identifier)->delete();
                }
            }
            $user->sessions()->whereNull('revoked_at')->update(['revoked_at' => now()]);
            $user->forceFill([
                'totp_secret' => null,
                'mfa_confirmed_at' => null,
                'recovery_code_hashes' => null,
                'remember_token' => Str::random(60),
            ])->save();

            $metadata = [
                'email' => $user->email,
                'reason' => $reason,
                'sessions_revoked' => $sessions->count(),
                'source' => 'server_cli',
            ];
            PlatformSecurityEvent::query()->create([
                'platform_user_id' => $user->id,
                'event_type' => 'platform.mfa.recovered',
                'severity' => 'warning',
                'metadata' => $metadata,
                'occurred_at' => now(),
            ]);
            $audit->record(null, 'platform.mfa.recovered', PlatformUser::class, (string) $user->id, $metadata);

            return ['sessions_revoked' => $sessions->count()];
        });

        if ($reset === false) {
            $this->components->error('No active Super Administrator matched that email. MFA was not changed.');

            return self::FAILURE;
        }

        $this->components->info('MFA enrollment reset. Sign in with the platform password and enroll a new authenticator.');

        return self::SUCCESS;
    }
}
