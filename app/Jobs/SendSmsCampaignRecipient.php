<?php

namespace App\Jobs;

use App\Models\PlatformSmsSetting;
use App\Models\SmsCampaignRecipient;
use App\Models\SmsContact;
use App\Models\TenantSmsAccount;
use App\Services\SmsWalletService;
use App\Services\TwilioSmsException;
use App\Services\TwilioSmsService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

class SendSmsCampaignRecipient implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 35;

    public function __construct(public readonly int $recipientId) {}

    public function handle(TwilioSmsService $twilio): void
    {
        // Claim the recipient with a conditional update so duplicate queue deliveries
        // cannot both pass a read-then-write check and submit the same SMS.
        $claimed = SmsCampaignRecipient::query()
            ->whereKey($this->recipientId)
            ->where('status', 'queued')
            ->update(['status' => 'processing', 'updated_at' => now()]);
        if ($claimed !== 1) {
            return;
        }

        $recipient = SmsCampaignRecipient::query()->with('campaign')->find($this->recipientId);
        if (! $recipient) {
            return;
        }
        $campaign = $recipient->campaign;
        try {
            // Consent may have changed while the campaign was waiting in the queue.
            // Recheck the owning account and message purpose immediately before sending.
            $contact = SmsContact::query()
                ->whereKey($recipient->contact_id)
                ->where('phone_e164', $recipient->phone_e164)
                ->where('account_type', $campaign->scope)
                ->when($campaign->scope === 'tenant', fn ($query) => $query->where('tenant_id', $campaign->tenant_id), fn ($query) => $query->whereNull('tenant_id'))
                ->first();
            $consentIsValid = $contact && $contact->consent_status === 'opted_in'
                && ($campaign->purpose !== 'marketing' || in_array($contact->consent_purpose, ['marketing', 'both'], true));
            if (! $consentIsValid) {
                $this->cancelWithoutSending($recipient, $campaign);

                return;
            }

            if ($campaign->scope === 'platform') {
                $account = PlatformSmsSetting::query()->firstOrFail();
            } else {
                $account = TenantSmsAccount::query()->where('tenant_id', $campaign->tenant_id)->where('status', 'active')->firstOrFail();
            }

            $result = $twilio->send($account, $recipient->phone_e164, $recipient->body, $recipient->id);
            DB::transaction(function () use ($recipient, $campaign, $result): void {
                $locked = SmsCampaignRecipient::query()->whereKey($recipient->id)->lockForUpdate()->firstOrFail();
                if (! in_array($locked->status, ['processing', 'unknown', 'submitted', 'sent', 'delivered'], true)) {
                    return;
                }
                $providerStatus = in_array($result['status'], ['accepted', 'queued', 'sending'], true) ? 'submitted' : $result['status'];
                $status = in_array($locked->status, ['sent', 'delivered'], true) ? $locked->status : $providerStatus;
                $locked->forceFill([
                    'status' => $status,
                    'twilio_message_sid' => $result['sid'],
                    'twilio_status' => $result['status'],
                    'submitted_at' => now(),
                ])->save();
                app(SmsWalletService::class)->capture($locked);
                $this->completeCampaignIfFinished($campaign->id);
            });
        } catch (Throwable $exception) {
            $unknown = $exception instanceof TwilioSmsException && $exception->outcomeUnknown;
            if ($unknown || $exception instanceof ConnectionException) {
                // An HTTP timeout/server error can be ambiguous. Keep the reservation and never
                // retry automatically because Twilio may have accepted the original request.
                $recipient->newQuery()->whereKey($recipient->id)->where('status', 'processing')->update([
                    'status' => 'unknown',
                    'error_code' => substr(class_basename($exception), 0, 80),
                ]);
                $this->setCampaignAttention($campaign->id);
            } else {
                $this->releaseFailedRecipient($recipient, $campaign, $exception);
            }
            report($exception);
        }
    }

    public function failed(Throwable $exception): void
    {
        $recipient = SmsCampaignRecipient::query()->with('campaign')->find($this->recipientId);
        if (! $recipient || ! in_array($recipient->status, ['queued', 'processing'], true)) {
            return;
        }

        // A worker can die after contacting Twilio but before persisting its response. Keep
        // the reserved segments and require an operator to reconcile the provider status.
        $recipient->forceFill([
            'status' => 'unknown',
            'error_code' => substr(class_basename($exception), 0, 80),
        ])->save();
        DB::table('sms_campaigns')->where('id', $recipient->campaign_id)
            ->whereNotIn('status', ['completed', 'cancelled'])
            ->update(['status' => 'needs_review', 'updated_at' => now()]);
    }

    private function completeCampaignIfFinished(int $campaignId): void
    {
        $remaining = SmsCampaignRecipient::query()->where('campaign_id', $campaignId)->whereIn('status', ['queued', 'processing', 'unknown'])->exists();
        if (! $remaining) {
            DB::table('sms_campaigns')->where('id', $campaignId)->update(['status' => 'completed', 'completed_at' => now(), 'updated_at' => now()]);
        }
    }

    private function setCampaignAttention(int $campaignId): void
    {
        DB::table('sms_campaigns')->where('id', $campaignId)->whereNotIn('status', ['completed', 'cancelled'])->update(['status' => 'needs_review', 'updated_at' => now()]);
    }

    private function releaseFailedRecipient(SmsCampaignRecipient $recipient, $campaign, Throwable $exception): void
    {
        DB::transaction(function () use ($recipient, $campaign, $exception): void {
            $locked = SmsCampaignRecipient::query()->whereKey($recipient->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'processing') {
                return;
            }
            $locked->forceFill([
                'status' => 'failed',
                'error_code' => substr(class_basename($exception), 0, 80),
            ])->save();
            app(SmsWalletService::class)->release($locked, 'Twilio rejected SMS before submission');
            $this->completeCampaignIfFinished($campaign->id);
        });
    }

    private function cancelWithoutSending(SmsCampaignRecipient $recipient, $campaign): void
    {
        DB::transaction(function () use ($recipient, $campaign): void {
            $locked = SmsCampaignRecipient::query()->whereKey($recipient->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'processing') {
                return;
            }
            $locked->forceFill(['status' => 'cancelled', 'error_code' => 'consent_not_valid'])->save();
            app(SmsWalletService::class)->release($locked, 'Recipient consent was not valid at send time');
            $this->completeCampaignIfFinished($campaign->id);
        });
    }
}
