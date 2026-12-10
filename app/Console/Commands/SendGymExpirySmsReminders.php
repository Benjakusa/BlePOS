<?php

namespace App\Console\Commands;

use App\Models\GymSubscription;
use App\Models\SmsAutomation;
use App\Models\TenantSmsAccount;
use App\Services\SmsAutomationDispatcher;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('sms:send-gym-expiry-reminders')]
#[Description('Queue consented SMS reminders for active gym memberships nearing expiry.')]
class SendGymExpirySmsReminders extends Command
{
    public function handle(SmsAutomationDispatcher $sms): int
    {
        $queued = 0;
        $accounts = TenantSmsAccount::query()->with('tenant')->where('status', 'active')->whereHas('tenant')->get();
        foreach ($accounts as $account) {
            $tenant = $account->tenant;
            $automation = SmsAutomation::query()->where('tenant_id', $tenant->id)
                ->where('event_key', 'gym_membership_expiring')->where('is_active', true)->first();
            if (! $automation) {
                continue;
            }
            $targetDate = now($tenant->timezone ?: 'UTC')->addDays($automation->days_before)->toDateString();
            $subscriptions = GymSubscription::withoutGlobalScopes()
                ->with('member')
                ->where('tenant_id', $tenant->id)
                ->where('status', 'active')
                ->whereDate('end_date', $targetDate)
                ->get();
            foreach ($subscriptions as $subscription) {
                $member = $subscription->member;
                if (! $member || ! $member->phone) {
                    continue;
                }
                $campaign = $sms->dispatch($tenant, 'gym_membership_expiring', $subscription->id, (string) $member->phone, [
                    'name' => (string) $member->name,
                    'member_name' => (string) $member->name,
                    'expiry_date' => $targetDate,
                    'trigger_key' => $targetDate,
                ]);
                $queued += $campaign ? 1 : 0;
            }
        }

        $this->components->info("Queued {$queued} gym membership SMS reminder campaign(s).");

        return self::SUCCESS;
    }
}
