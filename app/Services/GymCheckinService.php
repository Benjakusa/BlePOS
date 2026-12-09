<?php

namespace App\Services;

use App\Models\GymCheckin;
use App\Models\GymMember;
use App\Models\GymSubscription;
use Illuminate\Support\Facades\DB;

class GymCheckinService
{
    /**
     * Validate member subscription eligibility (blocking frozen, expired, or unsubscribed members)
     * and atomically record the check-in plus deduct session credits if applicable.
     *
     * @return array{ok: bool, error: ?string, checkin: ?GymCheckin}
     */
    public function checkIn(int $tenantId, ?int $shopId, GymMember $member, string $method = 'manual'): array
    {
        return DB::transaction(function () use ($tenantId, $shopId, $member, $method): array {
            $subscriptions = GymSubscription::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('member_id', $member->id)
                ->latest('id')
                ->lockForUpdate()
                ->get();

            $candidate = $subscriptions->first(
                fn (GymSubscription $sub): bool => in_array($sub->status, ['active', 'frozen'], true)
            );

            if (! $candidate) {
                $expired = $subscriptions->firstWhere('status', 'expired');
                if ($expired) {
                    return [
                        'ok' => false,
                        'error' => "{$member->name}'s subscription expired on {$expired->end_date->toDateString()}.",
                        'checkin' => null,
                    ];
                }

                return [
                    'ok' => false,
                    'error' => "No active subscription found for {$member->name}. Sell a Day Pass or renew a Membership Plan first.",
                    'checkin' => null,
                ];
            }

            $isFrozen = $candidate->status === 'frozen'
                || ($candidate->freeze_start !== null
                    && $candidate->freeze_end !== null
                    && $candidate->freeze_start->lte(today())
                    && $candidate->freeze_end->gte(today()));

            if ($isFrozen) {
                $until = $candidate->freeze_end ? ' until '.$candidate->freeze_end->toDateString() : '';

                return [
                    'ok' => false,
                    'error' => "{$member->name}'s subscription is frozen{$until}. Unfreeze before check-in.",
                    'checkin' => null,
                ];
            }

            if ($candidate->end_date !== null && $candidate->end_date->lt(today())) {
                $candidate->update(['status' => 'expired']);

                return [
                    'ok' => false,
                    'error' => "Subscription expired on {$candidate->end_date->toDateString()}.",
                    'checkin' => null,
                ];
            }

            if ($candidate->start_date !== null && $candidate->start_date->gt(today())) {
                return [
                    'ok' => false,
                    'error' => "Subscription for {$member->name} starts on {$candidate->start_date->toDateString()}.",
                    'checkin' => null,
                ];
            }

            if ($candidate->session_credits_remaining !== null) {
                if ($candidate->session_credits_remaining <= 0) {
                    return [
                        'ok' => false,
                        'error' => 'Member has 0 remaining session credits.',
                        'checkin' => null,
                    ];
                }
                $candidate->decrement('session_credits_remaining');
            }

            $checkin = GymCheckin::create([
                'tenant_id' => $tenantId,
                'shop_id' => $shopId ?? $member->shop_id,
                'member_id' => $member->id,
                'checked_in_at' => now(),
                'method' => $method,
            ]);

            return [
                'ok' => true,
                'error' => null,
                'checkin' => $checkin,
            ];
        });
    }
}
