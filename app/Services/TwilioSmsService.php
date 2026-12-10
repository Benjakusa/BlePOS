<?php

namespace App\Services;

use App\Models\PlatformSmsSetting;
use App\Models\Tenant;
use App\Models\TenantSmsAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class TwilioSmsService
{
    private const API_BASE = 'https://api.twilio.com/2010-04-01';

    private const MESSAGING_BASE = 'https://messaging.twilio.com/v1';

    public function verifyParent(PlatformSmsSetting $settings): array
    {
        $account = $this->apiRequest($settings->api_key_sid, $settings->api_key_secret)
            ->get(self::API_BASE.'/Accounts/'.$settings->account_sid.'.json');

        if (! $account->successful()) {
            throw new RuntimeException('Twilio parent account verification failed (HTTP '.$account->status().').');
        }

        return ['friendly_name' => (string) $account->json('friendly_name', 'Twilio account'), 'status' => (string) $account->json('status', 'unknown')];
    }

    public function provisionTenant(Tenant $tenant): TenantSmsAccount
    {
        return Cache::lock('twilio-tenant-provision:'.$tenant->id, 90)->block(15, fn (): TenantSmsAccount => $this->provisionTenantLocked($tenant));
    }

    private function provisionTenantLocked(Tenant $tenant): TenantSmsAccount
    {
        $settings = PlatformSmsSetting::query()->first();
        if (! $settings?->account_sid || ! $settings->api_key_sid || ! $settings->api_key_secret || ! $settings->auth_token) {
            throw new RuntimeException('Platform Twilio credentials must be configured before tenant activation.');
        }

        $account = TenantSmsAccount::query()->firstOrNew(['tenant_id' => $tenant->id]);
        if ($account->status === 'suspended') {
            throw new RuntimeException('Tenant SMS access is suspended.');
        }
        $account->status = 'provisioning';
        $account->last_error_code = null;
        $account->save();

        $friendlyName = 'BlePOS tenant '.$tenant->id;
        if (! $account->account_sid) {
            $account = $this->createOrRecoverSubaccount($account, $settings, $friendlyName);
        }

        if (! $account->api_key_sid || ! $account->api_key_secret) {
            $key = $this->createSubaccountApiKey($account);
            $account->forceFill(['api_key_sid' => $key['sid'], 'api_key_secret' => $key['secret']])->save();
        }

        if (! $account->messaging_service_sid) {
            $serviceSid = $this->createOrRecoverMessagingService($account, $friendlyName);
            $account->forceFill(['messaging_service_sid' => $serviceSid])->save();
        }

        $account->forceFill([
            'status' => 'active',
            'provisioned_at' => now(),
            'last_error_code' => null,
        ])->save();

        return $account;
    }

    /** @return array{sid: string, status: string} */
    public function send(PlatformSmsSetting|TenantSmsAccount $account, string $to, string $body, int $recipientId): array
    {
        if ($account instanceof PlatformSmsSetting) {
            $accountSid = (string) $account->account_sid;
            $keySid = (string) $account->api_key_sid;
            $keySecret = (string) $account->api_key_secret;
            $serviceSid = $account->messaging_service_sid;
            $sender = $account->sender_number;
        } else {
            if ($account->status !== 'active') {
                throw new RuntimeException('Tenant SMS service is not active.');
            }
            $accountSid = (string) $account->account_sid;
            $keySid = (string) $account->api_key_sid;
            $keySecret = (string) $account->api_key_secret;
            $serviceSid = $account->messaging_service_sid;
            $sender = $account->sender_number;
        }

        if (! $accountSid || ! $keySid || ! $keySecret || (! $serviceSid && ! $sender)) {
            throw new RuntimeException('Twilio account credentials and an approved sender are required before sending.');
        }

        $payload = ['To' => $to, 'Body' => $body];
        if ($serviceSid) {
            $payload['MessagingServiceSid'] = $serviceSid;
        } else {
            $payload['From'] = $sender;
        }
        $payload['StatusCallback'] = route('sms.webhook.status', ['recipient' => $recipientId]);

        try {
            $response = $this->apiRequest($keySid, $keySecret)
                ->asForm()
                ->post(self::API_BASE.'/Accounts/'.$accountSid.'/Messages.json', $payload);
        } catch (ConnectionException $exception) {
            throw new TwilioSmsException('Twilio message submission outcome is unknown.', true, $exception);
        }

        if (! $response->successful() || ! $response->json('sid')) {
            $code = (string) $response->json('code', $response->status());
            throw new TwilioSmsException(
                'Twilio SMS submission failed (code '.$code.').',
                $response->serverError(),
            );
        }

        return ['sid' => (string) $response->json('sid'), 'status' => (string) $response->json('status', 'queued')];
    }

    /** @return array{sid: string, auth_token: string} */
    private function createOrRecoverSubaccount(TenantSmsAccount $account, PlatformSmsSetting $settings, string $friendlyName): TenantSmsAccount
    {
        $base = $this->apiRequest($settings->api_key_sid, $settings->api_key_secret);
        $listed = $base->get(self::API_BASE.'/Accounts.json', ['FriendlyName' => $friendlyName, 'PageSize' => 50]);
        if (! $listed->successful()) {
            throw new RuntimeException('Twilio subaccount lookup failed (HTTP '.$listed->status().').');
        }

        $existing = collect($listed->json('accounts', []))->first(fn (array $candidate): bool => ($candidate['friendly_name'] ?? null) === $friendlyName && ($candidate['status'] ?? null) !== 'closed');
        if ($existing) {
            $account->forceFill(['account_sid' => $existing['sid']])->save();
            if (! $account->auth_token) {
                $details = $this->apiRequest($settings->account_sid, $settings->auth_token)
                    ->get(self::API_BASE.'/Accounts/'.$existing['sid'].'.json');
                if (! $details->successful() || ! $details->json('auth_token')) {
                    throw new RuntimeException('The existing Twilio subaccount auth token is unavailable; rotate it in Twilio before retrying provisioning.');
                }
                $account->forceFill(['auth_token' => (string) $details->json('auth_token')])->save();
            }

            return $account;
        }

        $created = $base->asForm()->post(self::API_BASE.'/Accounts.json', [
            'FriendlyName' => $friendlyName,
            'Status' => 'active',
        ]);
        if (! $created->successful() || ! $created->json('sid')) {
            throw new RuntimeException('Twilio subaccount creation failed (HTTP '.$created->status().').');
        }

        $account->forceFill(['account_sid' => (string) $created->json('sid')])->save();
        $authToken = $created->json('auth_token');
        if (! is_string($authToken) || $authToken === '') {
            $details = $this->apiRequest($settings->account_sid, $settings->auth_token)
                ->get(self::API_BASE.'/Accounts/'.$created->json('sid').'.json');
            $authToken = $details->successful() ? $details->json('auth_token') : null;
        }
        if (! is_string($authToken) || $authToken === '') {
            throw new RuntimeException('Twilio did not return the new subaccount auth token. Rotate it in Twilio before retrying provisioning.');
        }
        $account->forceFill(['auth_token' => $authToken])->save();

        return $account;
    }

    /** @return array{sid: string, secret: string} */
    private function createSubaccountApiKey(TenantSmsAccount $account): array
    {
        $response = $this->apiRequest($account->account_sid, $account->auth_token)
            ->asForm()
            ->post(self::API_BASE.'/Accounts/'.$account->account_sid.'/Keys.json', [
                'FriendlyName' => 'BlePOS tenant '.$account->tenant_id.' messaging',
            ]);

        if (! $response->successful() || ! $response->json('sid') || ! $response->json('secret')) {
            throw new RuntimeException('Twilio tenant API key provisioning failed (HTTP '.$response->status().').');
        }

        return ['sid' => (string) $response->json('sid'), 'secret' => (string) $response->json('secret')];
    }

    private function createOrRecoverMessagingService(TenantSmsAccount $account, string $friendlyName): string
    {
        $request = $this->messagingRequest($account->api_key_sid, $account->api_key_secret);
        $list = $request->get(self::MESSAGING_BASE.'/Services', ['PageSize' => 50]);
        if (! $list->successful()) {
            throw new RuntimeException('Twilio Messaging Service lookup failed (HTTP '.$list->status().').');
        }
        $existing = collect($list->json('services', []))->first(fn (array $service): bool => ($service['friendly_name'] ?? null) === $friendlyName.' SMS');
        if ($existing) {
            return (string) $existing['sid'];
        }

        $created = $request->asForm()->post(self::MESSAGING_BASE.'/Services', [
            'FriendlyName' => $friendlyName.' SMS',
            'InboundRequestUrl' => route('sms.webhook.inbound'),
            'InboundMethod' => 'POST',
            'StatusCallback' => route('sms.webhook.status'),
        ]);
        if (! $created->successful() || ! $created->json('sid')) {
            throw new RuntimeException('Twilio Messaging Service provisioning failed (HTTP '.$created->status().').');
        }

        return (string) $created->json('sid');
    }

    private function apiRequest(string $username, string $password): PendingRequest
    {
        return Http::acceptJson()->connectTimeout(5)->timeout(15)->withBasicAuth($username, $password);
    }

    private function messagingRequest(string $username, string $password): PendingRequest
    {
        return Http::acceptJson()->connectTimeout(5)->timeout(15)->withBasicAuth($username, $password);
    }
}
