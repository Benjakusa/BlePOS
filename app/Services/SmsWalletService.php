<?php

namespace App\Services;

use App\Models\SmsCampaignRecipient;
use App\Models\SmsWallet;
use App\Models\SmsWalletTransaction;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class SmsWalletService
{
    public function credit(int $tenantId, int $segments, string $reason, ?int $actorId, string $idempotencyKey): SmsWallet
    {
        if ($segments < 1) {
            throw new RuntimeException('SMS credit amount must be positive.');
        }

        return DB::transaction(function () use ($tenantId, $segments, $reason, $actorId, $idempotencyKey): SmsWallet {
            SmsWallet::query()->firstOrCreate(['tenant_id' => $tenantId]);
            $wallet = SmsWallet::query()->where('tenant_id', $tenantId)->lockForUpdate()->firstOrFail();
            $reference = 'credit:'.$idempotencyKey;
            $existing = SmsWalletTransaction::query()->where('reference', $reference)->first();
            if ($existing) {
                if ($existing->tenant_id !== $tenantId || $existing->segments !== $segments || $existing->reason !== $reason) {
                    throw new RuntimeException('This SMS credit request key was already used for a different credit.');
                }

                return $wallet;
            }
            $wallet->increment('available_segments', $segments);
            SmsWalletTransaction::query()->create([
                'tenant_id' => $tenantId,
                'sms_wallet_id' => $wallet->id,
                'type' => 'credit',
                'segments' => $segments,
                'reference' => $reference,
                'reason' => $reason,
                'actor_id' => $actorId,
            ]);

            return $wallet->refresh();
        });
    }

    public function capture(SmsCampaignRecipient $recipient): void
    {
        DB::transaction(function () use ($recipient): void {
            $locked = SmsCampaignRecipient::query()->whereKey($recipient->id)->lockForUpdate()->firstOrFail();
            $campaign = $locked->campaign()->lockForUpdate()->firstOrFail();
            if ($campaign->scope !== 'tenant') {
                return;
            }
            $reference = 'recipient:'.$locked->id.':consume';
            if (SmsWalletTransaction::query()->where('reference', $reference)->exists()) {
                return;
            }

            $wallet = SmsWallet::query()->where('tenant_id', $campaign->tenant_id)->lockForUpdate()->firstOrFail();
            if ($wallet->reserved_segments < $locked->segments) {
                throw new RuntimeException('SMS wallet reservation is missing for a submitted recipient.');
            }
            $wallet->decrement('reserved_segments', $locked->segments);
            $wallet->increment('consumed_segments', $locked->segments);
            SmsWalletTransaction::query()->create([
                'tenant_id' => $campaign->tenant_id,
                'sms_wallet_id' => $wallet->id,
                'type' => 'consume',
                'segments' => $locked->segments,
                'reference' => $reference,
                'reason' => 'Twilio accepted SMS submission',
                'actor_id' => $campaign->created_by,
            ]);
            $campaign->increment('charged_segments', $locked->segments);
        });
    }

    public function release(SmsCampaignRecipient $recipient, string $reason): void
    {
        DB::transaction(function () use ($recipient, $reason): void {
            $locked = SmsCampaignRecipient::query()->whereKey($recipient->id)->lockForUpdate()->firstOrFail();
            $campaign = $locked->campaign()->lockForUpdate()->firstOrFail();
            if ($campaign->scope !== 'tenant') {
                return;
            }
            $reference = 'recipient:'.$locked->id.':release';
            if (SmsWalletTransaction::query()->where('reference', $reference)->exists()) {
                return;
            }
            $wallet = SmsWallet::query()->where('tenant_id', $campaign->tenant_id)->lockForUpdate()->firstOrFail();
            if ($wallet->reserved_segments < $locked->segments) {
                throw new RuntimeException('SMS wallet reservation is missing for a failed recipient.');
            }
            $wallet->decrement('reserved_segments', $locked->segments);
            $wallet->increment('available_segments', $locked->segments);
            SmsWalletTransaction::query()->create([
                'tenant_id' => $campaign->tenant_id,
                'sms_wallet_id' => $wallet->id,
                'type' => 'release',
                'segments' => $locked->segments,
                'reference' => $reference,
                'reason' => $reason,
                'actor_id' => $campaign->created_by,
            ]);
        });
    }
}
