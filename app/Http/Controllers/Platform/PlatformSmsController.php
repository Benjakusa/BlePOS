<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\PlatformSmsSetting;
use App\Models\SmsCampaign;
use App\Models\SmsContact;
use App\Models\Tenant;
use App\Models\TenantSmsAccount;
use App\Models\TenantSmsRequest;
use App\Services\PlatformAuditRecorder;
use App\Services\SmsCampaignService;
use App\Services\SmsWalletService;
use App\Services\TwilioSmsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

class PlatformSmsController extends Controller
{
    public function index(): View
    {
        $settings = PlatformSmsSetting::query()->first();
        $requests = TenantSmsRequest::query()->with('tenant:id,name,slug')->where('status', 'pending')->latest('id')->paginate(20);
        $accounts = TenantSmsAccount::query()->with('tenant:id,name,slug')->latest('updated_at')->paginate(20, ['*'], 'accounts_page');
        $campaigns = SmsCampaign::query()->where('scope', 'platform')->latest('id')->limit(10)->get();
        $tenantUsage = DB::table('sms_campaigns')->where('scope', 'tenant')->selectRaw('tenant_id, SUM(charged_segments) as segments')->groupBy('tenant_id')->orderByDesc('segments')->limit(10)->get();

        return view('platform.sms.index', compact('settings', 'requests', 'accounts', 'campaigns', 'tenantUsage'));
    }

    public function updateSettings(Request $request, PlatformAuditRecorder $audit): RedirectResponse
    {
        $data = $request->validate([
            'account_sid' => ['required', 'regex:/^AC[0-9a-fA-F]{32}$/'],
            'api_key_sid' => ['required', 'regex:/^SK[0-9a-fA-F]{32}$/'],
            'api_key_secret' => ['nullable', 'string', 'max:500'],
            'auth_token' => ['nullable', 'string', 'max:500'],
            'messaging_service_sid' => ['nullable', 'regex:/^MG[0-9a-fA-F]{32}$/'],
            'sender_number' => ['nullable', 'regex:/^\+[1-9]\d{7,14}$/'],
            'max_campaign_recipients' => ['required', 'integer', 'min:1', 'max:100000'],
            'daily_segment_limit' => ['required', 'integer', 'min:1', 'max:1000000'],
        ]);
        $settings = PlatformSmsSetting::query()->firstOrNew(['id' => 1]);
        if (! $settings->exists && (empty($data['api_key_secret']) || empty($data['auth_token']))) {
            return back()->withErrors(['api_key_secret' => 'Enter the main API key secret and parent Auth Token for the first configuration.'])->withInput($request->except(['api_key_secret', 'auth_token']));
        }
        if ($settings->exists) {
            $accountChanged = $settings->account_sid !== $data['account_sid'];
            $keyChanged = $settings->api_key_sid !== $data['api_key_sid'];
            if (($accountChanged || $keyChanged) && empty($data['api_key_secret'])) {
                return back()->withErrors(['api_key_secret' => 'Enter the API key secret when changing the account or key SID.'])->withInput($request->except(['api_key_secret', 'auth_token']));
            }
            if ($accountChanged && empty($data['auth_token'])) {
                return back()->withErrors(['auth_token' => 'Enter the parent Auth Token when changing the account SID.'])->withInput($request->except(['api_key_secret', 'auth_token']));
            }
        }
        $settings->account_sid = $data['account_sid'];
        $settings->api_key_sid = $data['api_key_sid'];
        if (filled($data['api_key_secret'] ?? null)) {
            $settings->api_key_secret = $data['api_key_secret'];
        }
        if (filled($data['auth_token'] ?? null)) {
            $settings->auth_token = $data['auth_token'];
        }
        $settings->messaging_service_sid = $data['messaging_service_sid'] ?? null;
        $settings->sender_number = $data['sender_number'] ?? null;
        $settings->max_campaign_recipients = $data['max_campaign_recipients'];
        $settings->daily_segment_limit = $data['daily_segment_limit'];
        $settings->connection_status = 'configured';
        $settings->verified_at = null;
        $settings->save();
        $audit->record($request->user('platform')->id, 'platform.sms.settings_updated', PlatformSmsSetting::class, (string) $settings->id, [
            'account_sid' => $settings->account_sid,
            'messaging_service_configured' => (bool) $settings->messaging_service_sid,
            'sender_configured' => (bool) $settings->sender_number,
        ]);

        return back()->with('success', 'Platform Twilio settings saved. Test the connection before sending.');
    }

    public function testConnection(Request $request, TwilioSmsService $twilio, PlatformAuditRecorder $audit): RedirectResponse
    {
        $settings = PlatformSmsSetting::query()->firstOrFail();
        try {
            $details = $twilio->verifyParent($settings);
            $settings->forceFill(['connection_status' => 'connected', 'verified_at' => now()])->save();
            $audit->record($request->user('platform')->id, 'platform.sms.connection_verified', PlatformSmsSetting::class, (string) $settings->id, [
                'twilio_status' => $details['status'],
            ]);

            return back()->with('success', 'Twilio connection verified for '.$details['friendly_name'].'.');
        } catch (Throwable $exception) {
            $settings->forceFill(['connection_status' => 'failed', 'verified_at' => null])->save();
            report($exception);

            return back()->withErrors(['twilio' => 'Twilio could not verify these credentials. Check the account SID, Main API Key and network access.']);
        }
    }

    public function approveRequest(Request $request, TenantSmsRequest $smsRequest, TwilioSmsService $twilio, PlatformAuditRecorder $audit): RedirectResponse
    {
        abort_unless($smsRequest->status === 'pending', 409, 'This SMS activation request is no longer pending.');
        $tenant = Tenant::query()->findOrFail($smsRequest->tenant_id);
        try {
            $account = $twilio->provisionTenant($tenant);
        } catch (Throwable $exception) {
            TenantSmsAccount::query()->where('tenant_id', $tenant->id)->update([
                'status' => 'failed',
                'last_error_code' => substr(class_basename($exception), 0, 80),
            ]);
            report($exception);

            return back()->withErrors(['twilio' => 'Twilio tenant provisioning failed. The request remains pending so you can correct the parent setup and retry.']);
        }

        DB::transaction(function () use ($request, $smsRequest, $tenant, $account, $audit): void {
            $lockedRequest = TenantSmsRequest::query()->whereKey($smsRequest->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedRequest->status === 'pending', 409, 'This SMS activation request is no longer pending.');
            $lockedRequest->forceFill([
                'status' => 'approved',
                'reviewed_by' => $request->user('platform')->id,
                'review_note' => 'Twilio subaccount provisioned.',
                'reviewed_at' => now(),
            ])->save();
            $audit->record($request->user('platform')->id, 'platform.sms.tenant_activated', TenantSmsAccount::class, (string) $account->id, [
                'tenant_id' => $tenant->id,
                'request_id' => $lockedRequest->id,
                'account_sid' => $account->account_sid,
            ]);
        });

        return back()->with('success', 'Tenant SMS activated. Configure an approved sender before sending.');
    }

    public function rejectRequest(Request $request, TenantSmsRequest $smsRequest, PlatformAuditRecorder $audit): RedirectResponse
    {
        $data = $request->validate(['review_note' => ['required', 'string', 'min:8', 'max:1000']]);
        abort_unless($smsRequest->status === 'pending', 409);
        $smsRequest->forceFill([
            'status' => 'rejected',
            'reviewed_by' => $request->user('platform')->id,
            'review_note' => $data['review_note'],
            'reviewed_at' => now(),
        ])->save();
        $audit->record($request->user('platform')->id, 'platform.sms.activation_rejected', TenantSmsRequest::class, (string) $smsRequest->id, [
            'tenant_id' => $smsRequest->tenant_id,
            'reason' => $data['review_note'],
        ]);

        return back()->with('success', 'SMS activation request rejected with an audit record.');
    }

    public function updateTenantSender(Request $request, TenantSmsAccount $account, PlatformAuditRecorder $audit): RedirectResponse
    {
        $data = $request->validate([
            'messaging_service_sid' => ['nullable', 'regex:/^MG[0-9a-fA-F]{32}$/'],
            'sender_number' => ['nullable', 'regex:/^\+[1-9]\d{7,14}$/'],
            'daily_segment_limit' => ['sometimes', 'required', 'integer', 'min:1', 'max:1000000'],
        ]);
        abort_if(empty($data['messaging_service_sid']) && empty($data['sender_number']), 422, 'A Messaging Service SID or sender number is required.');
        $account->forceFill([
            'messaging_service_sid' => $data['messaging_service_sid'] ?? null,
            'sender_number' => $data['sender_number'] ?? null,
            'daily_segment_limit' => $data['daily_segment_limit'] ?? $account->daily_segment_limit,
        ])->save();
        $audit->record($request->user('platform')->id, 'platform.sms.sender_configured', TenantSmsAccount::class, (string) $account->id, [
            'tenant_id' => $account->tenant_id,
            'messaging_service_configured' => (bool) $account->messaging_service_sid,
            'sender_configured' => (bool) $account->sender_number,
        ]);

        return back()->with('success', 'Tenant sender configuration saved.');
    }

    public function suspendTenant(Request $request, TenantSmsAccount $account, PlatformAuditRecorder $audit): RedirectResponse
    {
        $account->forceFill(['status' => 'suspended', 'suspended_at' => now()])->save();
        $audit->record($request->user('platform')->id, 'platform.sms.tenant_suspended', TenantSmsAccount::class, (string) $account->id, ['tenant_id' => $account->tenant_id]);

        return back()->with('success', 'Tenant SMS sending has been suspended.');
    }

    public function reactivateTenant(Request $request, TenantSmsAccount $account, PlatformAuditRecorder $audit): RedirectResponse
    {
        abort_unless($account->account_sid && $account->api_key_sid && $account->api_key_secret, 409, 'The Twilio subaccount is incomplete and cannot be reactivated.');
        $account->forceFill(['status' => 'active', 'suspended_at' => null])->save();
        $audit->record($request->user('platform')->id, 'platform.sms.tenant_reactivated', TenantSmsAccount::class, (string) $account->id, ['tenant_id' => $account->tenant_id]);

        return back()->with('success', 'Tenant SMS sending has been reactivated.');
    }

    public function creditWallet(Request $request, Tenant $tenant, SmsWalletService $wallets, PlatformAuditRecorder $audit): RedirectResponse
    {
        $data = $request->validate([
            'segments' => ['required', 'integer', 'min:1', 'max:10000000'],
            'reason' => ['required', 'string', 'min:8', 'max:255'],
            'idempotency_key' => ['required', 'uuid'],
        ]);
        $wallet = $wallets->credit($tenant->id, $data['segments'], $data['reason'], $request->user('platform')->id, $data['idempotency_key']);
        $audit->record($request->user('platform')->id, 'platform.sms.wallet_credited', 'App\\Models\\SmsWallet', (string) $wallet->id, [
            'tenant_id' => $tenant->id,
            'segments' => $data['segments'],
            'reason' => $data['reason'],
        ]);

        return back()->with('success', 'SMS segments credited to the tenant wallet.');
    }

    public function contacts(Request $request): View
    {
        $contacts = SmsContact::query()->where('account_type', 'platform')->whereNull('tenant_id')->orderByDesc('id')->paginate(30);

        return view('platform.sms.contacts', compact('contacts'));
    }

    public function storeContact(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'phone_e164' => ['required', 'regex:/^\+[1-9]\d{7,14}$/', 'max:20'],
            'consent_purpose' => ['required', 'in:transactional,marketing,both'],
            'consent_source' => ['required', 'string', 'max:160'],
            'consent_confirmed' => ['accepted'],
        ]);
        abort_if(SmsContact::query()->where('account_type', 'platform')->whereNull('tenant_id')->where('phone_e164', $data['phone_e164'])->exists(), 422, 'This number is already in platform contacts.');
        SmsContact::query()->create([
            'account_type' => 'platform', 'name' => $data['name'], 'phone_e164' => $data['phone_e164'],
            'consent_status' => 'opted_in', 'consent_purpose' => $data['consent_purpose'],
            'consent_source' => $data['consent_source'], 'consented_at' => now(),
        ]);

        return back()->with('success', 'Platform contact added.');
    }

    public function createCampaign(): View
    {
        $settings = PlatformSmsSetting::query()->first();
        abort_unless($settings?->connection_status === 'connected' && ($settings->messaging_service_sid || $settings->sender_number), 403, 'Verify Twilio and configure a platform sender before creating campaigns.');
        $contacts = SmsContact::query()->where('account_type', 'platform')->whereNull('tenant_id')->where('consent_status', 'opted_in')->orderBy('name')->get();

        $submissionKey = (string) Str::uuid();

        return view('platform.sms.campaign-create', compact('contacts', 'submissionKey'));
    }

    public function storeCampaign(Request $request, SmsCampaignService $campaigns): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'], 'purpose' => ['required', 'in:transactional,marketing'],
            'body' => ['required', 'string', 'max:1600'], 'idempotency_key' => ['required', 'uuid'],
            'contact_ids' => ['required', 'array', 'min:1', 'max:5000'],
            'contact_ids.*' => ['required', 'integer'],
        ]);
        $campaign = $campaigns->create('platform', null, $request->user('platform')->id, $data['name'], $data['purpose'], $data['body'], $data['contact_ids'], $data['idempotency_key']);

        return redirect()->route('platform.sms.campaigns.show', $campaign)->with('success', 'Platform SMS campaign queued.');
    }

    public function showCampaign(SmsCampaign $campaign): View
    {
        abort_unless($campaign->scope === 'platform' && $campaign->tenant_id === null, 404);
        $campaign->load(['recipients' => fn ($query) => $query->orderBy('id')]);

        return view('platform.sms.campaign-show', compact('campaign'));
    }
}
