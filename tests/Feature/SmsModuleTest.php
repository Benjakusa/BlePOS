<?php

namespace Tests\Feature;

use App\Jobs\SendSmsCampaignRecipient;
use App\Models\PlatformSmsSetting;
use App\Models\SmsCampaign;
use App\Models\SmsCampaignRecipient;
use App\Models\SmsContact;
use App\Models\SmsDeliveryEvent;
use App\Models\SmsWallet;
use App\Models\SmsWalletTransaction;
use App\Models\Tenant;
use App\Models\TenantRole;
use App\Models\TenantSmsAccount;
use App\Models\User;
use App\Services\SmsCampaignService;
use App\Services\SmsWalletService;
use App\Services\TwilioSmsService;
use App\Services\TwilioWebhookVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SmsModuleTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_owner_can_request_activation_and_staff_cannot(): void
    {
        $tenant = Tenant::factory()->create(['owner_email' => 'owner@sms.test']);
        $ownerRole = TenantRole::query()->create(['tenant_id' => $tenant->id, 'name' => 'Owner', 'slug' => 'owner', 'is_system' => true]);
        $owner = User::factory()->forTenant($tenant)->create(['email' => $tenant->owner_email]);
        $owner->roles()->attach($ownerRole->id);

        $this->actingAs($owner)->post(route('tenant.sms.request'), [
            'business_use' => 'Send membership expiry reminders and parcel arrival updates to opted-in clients.',
        ])->assertRedirect();
        $this->assertDatabaseHas('tenant_sms_requests', ['tenant_id' => $tenant->id, 'status' => 'pending']);

        $staffRole = TenantRole::query()->create(['tenant_id' => $tenant->id, 'name' => 'Staff', 'slug' => 'sms-staff']);
        $staff = User::factory()->forTenant($tenant)->create(['email' => 'staff@sms.test']);
        $staff->roles()->attach($staffRole->id);
        $this->actingAs($staff)->post(route('tenant.sms.request'), [
            'business_use' => 'Send membership expiry reminders and parcel arrival updates to opted-in clients.',
        ])->assertForbidden();
    }

    public function test_campaign_reserves_segments_once_and_rejects_contacts_from_other_tenants(): void
    {
        Queue::fake();
        $tenant = Tenant::factory()->create();
        $otherTenant = Tenant::factory()->create();
        TenantSmsAccount::query()->create(['tenant_id' => $tenant->id, 'status' => 'active', 'account_sid' => 'AC'.str_repeat('a', 32), 'api_key_sid' => 'SK'.str_repeat('b', 32), 'api_key_secret' => 'secret', 'sender_number' => '+254700000001']);
        $wallet = SmsWallet::query()->create(['tenant_id' => $tenant->id, 'available_segments' => 10]);
        $contact = SmsContact::query()->create([
            'tenant_id' => $tenant->id, 'account_type' => 'tenant', 'name' => 'Amina Njeri', 'phone_e164' => '+254700000002',
            'consent_status' => 'opted_in', 'consent_purpose' => 'transactional', 'consent_source' => 'Signed member form', 'consented_at' => now(),
        ]);
        $otherContact = SmsContact::query()->create([
            'tenant_id' => $otherTenant->id, 'account_type' => 'tenant', 'name' => 'Other Client', 'phone_e164' => '+254700000003',
            'consent_status' => 'opted_in', 'consent_purpose' => 'transactional', 'consent_source' => 'Signed member form', 'consented_at' => now(),
        ]);

        $campaign = app(SmsCampaignService::class)->create('tenant', $tenant->id, 7, 'Expiry reminders', 'transactional', 'Hi {{first_name}}, expiry on {{account_number}}', [$contact->id], '11111111-1111-4111-8111-111111111111');
        $this->assertSame('queued', $campaign->status);
        $this->assertSame('Hi Amina, expiry on ', $campaign->recipients()->firstOrFail()->body);
        $this->assertSame(1, $wallet->fresh()->reserved_segments);
        $this->assertSame(9, $wallet->fresh()->available_segments);

        try {
            app(SmsCampaignService::class)->create('tenant', $tenant->id, 7, 'Cross tenant', 'transactional', 'Hello', [$otherContact->id], '22222222-2222-4222-8222-222222222222');
            $this->fail('A cross-tenant contact must be rejected.');
        } catch (ValidationException) {
            $this->assertSame(1, SmsCampaign::query()->where('tenant_id', $tenant->id)->count());
            $this->assertSame(1, $wallet->fresh()->reserved_segments);
        }
    }

    public function test_platform_send_uses_only_parent_account_credentials_and_resource(): void
    {
        Http::fake(['api.twilio.com/*' => Http::response(['sid' => 'SM'.str_repeat('c', 32), 'status' => 'queued'], 201)]);
        $settings = PlatformSmsSetting::query()->create([
            'account_sid' => 'AC'.str_repeat('a', 32), 'api_key_sid' => 'SK'.str_repeat('b', 32),
            'api_key_secret' => 'platform-key-secret', 'auth_token' => 'platform-auth-token',
            'sender_number' => '+254700000001', 'connection_status' => 'connected',
        ]);

        $result = app(TwilioSmsService::class)->send($settings, '+254700000002', 'Platform message', 42);

        $this->assertSame('SM'.str_repeat('c', 32), $result['sid']);
        Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->url(), '/Accounts/'.$settings->account_sid.'/Messages.json')
            && $request->data()['From'] === '+254700000001'
            && $request->data()['To'] === '+254700000002'
            && $request->data()['Body'] === 'Platform message');
    }

    public function test_tenant_provisioning_reuses_the_same_subaccount_and_creates_child_resources(): void
    {
        $tenant = Tenant::factory()->create();
        $settings = PlatformSmsSetting::query()->create([
            'account_sid' => 'AC'.str_repeat('a', 32), 'api_key_sid' => 'SK'.str_repeat('b', 32),
            'api_key_secret' => 'main-key-secret', 'auth_token' => 'parent-auth-token', 'connection_status' => 'connected',
        ]);
        Http::fake([
            'api.twilio.com/2010-04-01/Accounts.json*' => Http::sequence()
                ->push(['accounts' => []], 200)
                ->push(['sid' => 'AC'.str_repeat('c', 32), 'auth_token' => 'child-auth-token', 'status' => 'active'], 201),
            'api.twilio.com/2010-04-01/Accounts/*/Keys.json' => Http::response(['sid' => 'SK'.str_repeat('d', 32), 'secret' => 'child-key-secret'], 201),
            'messaging.twilio.com/v1/Services*' => Http::sequence()
                ->push(['services' => []], 200)
                ->push(['sid' => 'MG'.str_repeat('e', 32)], 201),
        ]);

        $service = app(TwilioSmsService::class);
        $account = $service->provisionTenant($tenant);

        $this->assertSame('active', $account->status);
        $this->assertSame('AC'.str_repeat('c', 32), $account->account_sid);
        $this->assertSame('SK'.str_repeat('d', 32), $account->api_key_sid);
        $this->assertSame('MG'.str_repeat('e', 32), $account->messaging_service_sid);
        $this->assertSame('child-auth-token', $account->auth_token);
        $this->assertNotSame('child-key-secret', $account->getRawOriginal('api_key_secret'));

        $service->provisionTenant($tenant);
        Http::assertSentCount(5);
    }

    public function test_signed_delivery_callback_is_idempotent_and_captures_reserved_tenant_segments(): void
    {
        $tenant = Tenant::factory()->create();
        $account = TenantSmsAccount::query()->create([
            'tenant_id' => $tenant->id, 'account_sid' => 'AC'.str_repeat('a', 32), 'auth_token' => 'child-auth-token',
            'api_key_sid' => 'SK'.str_repeat('b', 32), 'api_key_secret' => 'child-key-secret',
            'status' => 'active', 'sender_number' => '+254700000001',
        ]);
        $wallet = SmsWallet::query()->create(['tenant_id' => $tenant->id, 'available_segments' => 0, 'reserved_segments' => 1]);
        $campaign = SmsCampaign::query()->create([
            'scope' => 'tenant', 'tenant_id' => $tenant->id, 'name' => 'Status test', 'purpose' => 'transactional',
            'body' => 'Hello', 'status' => 'queued', 'idempotency_key' => '33333333-3333-4333-8333-333333333333',
            'recipient_count' => 1, 'estimated_segments' => 1,
        ]);
        $recipient = SmsCampaignRecipient::query()->create([
            'campaign_id' => $campaign->id, 'tenant_id' => $tenant->id, 'phone_e164' => '+254700000002',
            'body' => 'Hello', 'segments' => 1, 'status' => 'unknown',
        ]);
        $parameters = [
            'AccountSid' => $account->account_sid,
            'MessageSid' => 'SM'.str_repeat('f', 32),
            'MessageStatus' => 'delivered',
        ];
        ksort($parameters, SORT_STRING);
        $url = route('sms.webhook.status', ['recipient' => $recipient->id]);
        $payload = $url;
        foreach ($parameters as $key => $value) {
            $payload .= $key.$value;
        }
        $signature = base64_encode(hash_hmac('sha1', $payload, 'child-auth-token', true));

        $this->post($url, $parameters, ['X-Twilio-Signature' => $signature])->assertNoContent();
        $this->post($url, $parameters, ['X-Twilio-Signature' => $signature])->assertNoContent();

        $this->assertSame('delivered', $recipient->fresh()->status);
        $this->assertSame('SM'.str_repeat('f', 32), $recipient->fresh()->twilio_message_sid);
        $this->assertSame(0, $wallet->fresh()->reserved_segments);
        $this->assertSame(1, $wallet->fresh()->consumed_segments);
        $this->assertSame(1, SmsWalletTransaction::query()->where('type', 'consume')->count());
        $this->assertSame(1, SmsDeliveryEvent::query()->count());
    }

    public function test_signed_callback_from_one_tenant_cannot_update_another_tenants_recipient(): void
    {
        $senderTenant = Tenant::factory()->create();
        $recipientTenant = Tenant::factory()->create();
        $senderAccount = TenantSmsAccount::query()->create([
            'tenant_id' => $senderTenant->id, 'account_sid' => 'AC'.str_repeat('a', 32), 'auth_token' => 'sender-auth-token',
            'api_key_sid' => 'SK'.str_repeat('b', 32), 'api_key_secret' => 'sender-api-secret', 'status' => 'active',
        ]);
        $campaign = SmsCampaign::query()->create([
            'scope' => 'tenant', 'tenant_id' => $recipientTenant->id, 'name' => 'Private campaign', 'purpose' => 'transactional',
            'body' => 'Private', 'status' => 'queued', 'idempotency_key' => '55555555-5555-4555-8555-555555555555',
            'recipient_count' => 1, 'estimated_segments' => 1,
        ]);
        $recipient = SmsCampaignRecipient::query()->create([
            'campaign_id' => $campaign->id, 'tenant_id' => $recipientTenant->id, 'phone_e164' => '+254700000099',
            'body' => 'Private', 'segments' => 1, 'status' => 'submitted', 'twilio_message_sid' => 'SM'.str_repeat('c', 32),
        ]);
        $parameters = [
            'AccountSid' => $senderAccount->account_sid,
            'MessageSid' => $recipient->twilio_message_sid,
            'MessageStatus' => 'delivered',
        ];
        ksort($parameters, SORT_STRING);
        $url = route('sms.webhook.status', ['recipient' => $recipient->id]);
        $payload = $url;
        foreach ($parameters as $key => $value) {
            $payload .= $key.$value;
        }
        $signature = base64_encode(hash_hmac('sha1', $payload, 'sender-auth-token', true));

        $this->post($url, $parameters, ['X-Twilio-Signature' => $signature])->assertForbidden();

        $this->assertSame('submitted', $recipient->fresh()->status);
        $this->assertSame(0, SmsDeliveryEvent::query()->count());
    }

    public function test_platform_wallet_credit_is_idempotent(): void
    {
        $tenant = Tenant::factory()->create();
        $wallets = app(SmsWalletService::class);
        $key = '44444444-4444-4444-8444-444444444444';

        $wallets->credit($tenant->id, 25, 'Initial SMS allocation', 1, $key);
        $wallets->credit($tenant->id, 25, 'Initial SMS allocation', 1, $key);

        $wallet = SmsWallet::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame(25, $wallet->available_segments);
        $this->assertSame(1, SmsWalletTransaction::query()->where('type', 'credit')->count());
    }

    public function test_twilio_signature_verification_covers_url_and_sorted_parameters(): void
    {
        $verifier = new TwilioWebhookVerifier;
        $url = 'https://example.test/api/sms/webhooks/status?recipient=5';
        $parameters = ['MessageSid' => 'SM123', 'AccountSid' => 'AC123', 'MessageStatus' => 'delivered'];
        ksort($parameters, SORT_STRING);
        $payload = $url;
        foreach ($parameters as $key => $value) {
            $payload .= $key.$value;
        }
        $signature = base64_encode(hash_hmac('sha1', $payload, 'auth-token', true));

        $this->assertTrue($verifier->verify($url, $parameters, $signature, 'auth-token'));
        $this->assertFalse($verifier->verify($url, $parameters, $signature, 'different-token'));
    }

    public function test_duplicate_queue_delivery_cannot_submit_a_recipient_twice(): void
    {
        Http::fake(['api.twilio.com/*' => Http::response(['sid' => 'SM'.str_repeat('d', 32), 'status' => 'queued'], 201)]);
        $tenant = Tenant::factory()->create();
        TenantSmsAccount::query()->create([
            'tenant_id' => $tenant->id, 'account_sid' => 'AC'.str_repeat('a', 32), 'auth_token' => 'child-auth-token',
            'api_key_sid' => 'SK'.str_repeat('b', 32), 'api_key_secret' => 'child-api-secret',
            'status' => 'active', 'sender_number' => '+254700000001',
        ]);
        SmsWallet::query()->create(['tenant_id' => $tenant->id, 'available_segments' => 0, 'reserved_segments' => 1]);
        $contact = SmsContact::query()->create([
            'tenant_id' => $tenant->id, 'account_type' => 'tenant', 'name' => 'Amina', 'phone_e164' => '+254700000002',
            'consent_status' => 'opted_in', 'consent_purpose' => 'transactional', 'consent_source' => 'Signed form', 'consented_at' => now(),
        ]);
        $campaign = SmsCampaign::query()->create([
            'scope' => 'tenant', 'tenant_id' => $tenant->id, 'name' => 'Notice', 'purpose' => 'transactional',
            'body' => 'Hello', 'status' => 'queued', 'idempotency_key' => '66666666-6666-4666-8666-666666666666',
            'recipient_count' => 1, 'estimated_segments' => 1,
        ]);
        $recipient = SmsCampaignRecipient::query()->create([
            'campaign_id' => $campaign->id, 'tenant_id' => $tenant->id, 'contact_id' => $contact->id,
            'phone_e164' => $contact->phone_e164, 'body' => 'Hello', 'segments' => 1, 'status' => 'queued',
        ]);

        $job = new SendSmsCampaignRecipient($recipient->id);
        $job->handle(app(TwilioSmsService::class));
        $job->handle(app(TwilioSmsService::class));

        Http::assertSentCount(1);
        $this->assertSame('submitted', $recipient->fresh()->status);
        $this->assertSame(1, SmsWalletTransaction::query()->where('type', 'consume')->count());
    }

    public function test_worker_releases_reservation_if_contact_opts_out_before_send(): void
    {
        Http::fake();
        $tenant = Tenant::factory()->create();
        TenantSmsAccount::query()->create([
            'tenant_id' => $tenant->id, 'account_sid' => 'AC'.str_repeat('a', 32), 'auth_token' => 'child-auth-token',
            'api_key_sid' => 'SK'.str_repeat('b', 32), 'api_key_secret' => 'child-api-secret',
            'status' => 'active', 'sender_number' => '+254700000001',
        ]);
        $wallet = SmsWallet::query()->create(['tenant_id' => $tenant->id, 'available_segments' => 0, 'reserved_segments' => 1]);
        $contact = SmsContact::query()->create([
            'tenant_id' => $tenant->id, 'account_type' => 'tenant', 'name' => 'Amina', 'phone_e164' => '+254700000003',
            'consent_status' => 'opted_out', 'consent_purpose' => 'transactional', 'consent_source' => 'Signed form', 'consented_at' => now(), 'opted_out_at' => now(),
        ]);
        $campaign = SmsCampaign::query()->create([
            'scope' => 'tenant', 'tenant_id' => $tenant->id, 'name' => 'Notice', 'purpose' => 'transactional',
            'body' => 'Hello', 'status' => 'queued', 'idempotency_key' => '77777777-7777-4777-8777-777777777777',
            'recipient_count' => 1, 'estimated_segments' => 1,
        ]);
        $recipient = SmsCampaignRecipient::query()->create([
            'campaign_id' => $campaign->id, 'tenant_id' => $tenant->id, 'contact_id' => $contact->id,
            'phone_e164' => $contact->phone_e164, 'body' => 'Hello', 'segments' => 1, 'status' => 'queued',
        ]);

        (new SendSmsCampaignRecipient($recipient->id))->handle(app(TwilioSmsService::class));

        Http::assertNothingSent();
        $this->assertSame('cancelled', $recipient->fresh()->status);
        $this->assertSame(1, $wallet->fresh()->available_segments);
        $this->assertSame(0, $wallet->fresh()->reserved_segments);
        $this->assertSame(1, SmsWalletTransaction::query()->where('type', 'release')->count());
    }
}
