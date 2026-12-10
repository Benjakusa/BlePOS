<?php

namespace App\Http\Controllers;

use App\Models\PlatformSmsSetting;
use App\Models\SmsCampaignRecipient;
use App\Models\SmsContact;
use App\Models\SmsDeliveryEvent;
use App\Models\TenantSmsAccount;
use App\Services\SmsWalletService;
use App\Services\TwilioWebhookVerifier;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class SmsWebhookController extends Controller
{
    public function status(Request $request, TwilioWebhookVerifier $verifier, SmsWalletService $wallets): Response
    {
        $context = $this->accountContext($request, $verifier);
        abort_unless($context, 403);
        [$accountSid, $tenantId] = $context;
        $messageSid = (string) $request->input('MessageSid', '');
        $status = strtolower((string) $request->input('MessageStatus', ''));
        abort_unless($messageSid !== '' && in_array($status, ['accepted', 'queued', 'sending', 'sent', 'delivered', 'undelivered', 'failed', 'canceled'], true), 422);

        $recipient = SmsCampaignRecipient::query()->where('twilio_message_sid', $messageSid)->first();
        if (! $recipient && $request->integer('recipient') > 0) {
            $recipient = SmsCampaignRecipient::query()->with('campaign')->find($request->integer('recipient'));
        }
        if (! $recipient) {
            return response('', 204);
        }
        $recipient->loadMissing('campaign');
        $belongsToAccount = $tenantId === null
            ? $recipient->campaign->scope === 'platform'
            : $recipient->campaign->scope === 'tenant' && (int) $recipient->campaign->tenant_id === $tenantId;
        abort_unless($belongsToAccount, 403);

        try {
            SmsDeliveryEvent::query()->firstOrCreate([
                'account_sid' => $accountSid,
                'message_sid' => $messageSid,
                'message_status' => $status,
            ], [
                'error_code' => $request->input('ErrorCode'),
                'received_at' => now(),
            ]);
        } catch (QueryException) {
            // Keep processing the idempotent state update if a concurrent callback inserted it.
        }

        $mappedStatus = match ($status) {
            'accepted', 'queued', 'sending' => 'submitted',
            'sent' => 'sent',
            'delivered' => 'delivered',
            'failed', 'undelivered' => 'undelivered',
            'canceled' => 'cancelled',
            default => $recipient->status,
        };
        $rank = ['queued' => 1, 'processing' => 1, 'unknown' => 1, 'submitted' => 1, 'sent' => 2, 'delivered' => 3, 'undelivered' => 3, 'cancelled' => 3, 'failed' => 3];
        $currentRank = $rank[$recipient->status] ?? 0;
        $incomingRank = $rank[$mappedStatus] ?? 0;
        if ($recipient->status === 'delivered' || $incomingRank < $currentRank || ($incomingRank === $currentRank && $currentRank === 3 && $mappedStatus !== 'delivered')) {
            $mappedStatus = $recipient->status;
        }
        $recipient->forceFill([
            'twilio_message_sid' => $messageSid,
            'status' => $mappedStatus,
            'twilio_status' => $status,
            'error_code' => $request->input('ErrorCode') ?: $recipient->error_code,
            'delivered_at' => $status === 'delivered' ? ($recipient->delivered_at ?? now()) : $recipient->delivered_at,
        ])->save();
        $wallets->capture($recipient);
        $remaining = SmsCampaignRecipient::query()->where('campaign_id', $recipient->campaign_id)
            ->whereIn('status', ['queued', 'processing', 'unknown'])->exists();
        if (! $remaining) {
            DB::table('sms_campaigns')->where('id', $recipient->campaign_id)->update([
                'status' => 'completed',
                'completed_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return response('', 204);
    }

    public function inbound(Request $request, TwilioWebhookVerifier $verifier): Response
    {
        $context = $this->accountContext($request, $verifier);
        abort_unless($context, 403);
        [, $tenantId] = $context;
        $phone = (string) $request->input('From', '');
        $keyword = strtoupper(trim((string) $request->input('Body', '')));
        if (preg_match('/^\+[1-9]\d{7,14}$/', $phone) && in_array($keyword, ['STOP', 'STOPALL', 'UNSUBSCRIBE', 'CANCEL', 'END', 'QUIT'], true)) {
            $contactQuery = SmsContact::query()->where('phone_e164', $phone)->where('account_type', $tenantId === null ? 'platform' : 'tenant');
            $tenantId === null ? $contactQuery->whereNull('tenant_id') : $contactQuery->where('tenant_id', $tenantId);
            $contactQuery->update(['consent_status' => 'opted_out', 'opted_out_at' => now(), 'updated_at' => now()]);
        } elseif (preg_match('/^\+[1-9]\d{7,14}$/', $phone) && in_array($keyword, ['START', 'UNSTOP'], true)) {
            $contactQuery = SmsContact::query()->where('phone_e164', $phone)->where('account_type', $tenantId === null ? 'platform' : 'tenant');
            $tenantId === null ? $contactQuery->whereNull('tenant_id') : $contactQuery->where('tenant_id', $tenantId);
            $contactQuery->update([
                'consent_status' => 'opted_in',
                'consent_purpose' => 'both',
                'consent_source' => 'inbound '.$keyword,
                'consented_at' => now(),
                'opted_out_at' => null,
                'updated_at' => now(),
            ]);
        }

        return response('<Response/>', 200)->header('Content-Type', 'text/xml; charset=UTF-8');
    }

    /** @return array{string, ?int}|null */
    private function accountContext(Request $request, TwilioWebhookVerifier $verifier): ?array
    {
        $accountSid = (string) $request->input('AccountSid', '');
        if (! preg_match('/^AC[0-9a-fA-F]{32}$/', $accountSid)) {
            return null;
        }
        $platform = PlatformSmsSetting::query()->where('account_sid', $accountSid)->first();
        if ($platform) {
            $authToken = (string) $platform->auth_token;
            $tenantId = null;
        } else {
            $tenant = TenantSmsAccount::query()->where('account_sid', $accountSid)->first();
            if (! $tenant) {
                return null;
            }
            $authToken = (string) $tenant->auth_token;
            $tenantId = (int) $tenant->tenant_id;
        }

        return $verifier->verify($request->fullUrl(), $request->post(), (string) $request->header('X-Twilio-Signature'), $authToken)
            ? [$accountSid, $tenantId]
            : null;
    }
}
