<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\SmsAutomation;
use App\Models\SmsCampaign;
use App\Models\SmsContact;
use App\Models\SmsWallet;
use App\Models\Tenant;
use App\Models\TenantSmsAccount;
use App\Models\TenantSmsRequest;
use App\Services\SmsCampaignService;
use App\Services\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class TenantSmsController extends Controller
{
    public function index(): View
    {
        $tenant = TenantContext::getTenant();
        abort_if(! $tenant, 403);
        $account = TenantSmsAccount::query()->where('tenant_id', $tenant->id)->first();
        $latestRequest = TenantSmsRequest::query()->where('tenant_id', $tenant->id)->latest('id')->first();
        $wallet = SmsWallet::query()->where('tenant_id', $tenant->id)->first();
        $campaigns = SmsCampaign::query()->where('scope', 'tenant')->where('tenant_id', $tenant->id)->latest('id')->paginate(15);
        $automations = SmsAutomation::query()->where('tenant_id', $tenant->id)->orderBy('event_key')->get()->keyBy('event_key');
        $contactsCount = SmsContact::query()->where('account_type', 'tenant')->where('tenant_id', $tenant->id)->count();
        $stats = DB::table('sms_campaign_recipients')->where('tenant_id', $tenant->id)->selectRaw(
            "SUM(CASE WHEN status IN ('submitted','sent','delivered','undelivered') THEN 1 ELSE 0 END) AS sent_count, SUM(CASE WHEN status = 'delivered' THEN 1 ELSE 0 END) AS delivered_count, SUM(CASE WHEN status IN ('failed','unknown') THEN 1 ELSE 0 END) AS failed_count, SUM(CASE WHEN status IN ('queued','processing') THEN 1 ELSE 0 END) AS pending_count"
        )->first();

        return view('tenant.sms.index', compact('tenant', 'account', 'latestRequest', 'wallet', 'campaigns', 'contactsCount', 'stats', 'automations'));
    }

    public function updateAutomation(Request $request, string $eventKey): RedirectResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if(! $tenant, 403);
        abort_unless(in_array($eventKey, ['gym_membership_expiring', 'parcel_received', 'parcel_arrived'], true), 404);
        $data = $request->validate([
            'is_active' => ['nullable', 'boolean'],
            'days_before' => ['nullable', 'integer', 'min:0', 'max:30'],
            'message_template' => ['required', 'string', 'min:5', 'max:1600'],
        ]);
        SmsAutomation::query()->updateOrCreate(
            ['tenant_id' => $tenant->id, 'event_key' => $eventKey],
            [
                'is_active' => $request->boolean('is_active'),
                'days_before' => $eventKey === 'gym_membership_expiring' ? (int) ($data['days_before'] ?? 3) : 0,
                'message_template' => $data['message_template'],
                'updated_by' => $request->user()->id,
            ],
        );

        return back()->with('success', 'SMS automation settings saved. Messages will only go to opted-in contacts with available SMS credits.');
    }

    public function requestActivation(Request $request): RedirectResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if(! $tenant, 403);
        abort_unless($request->user()->isTenantOwner() || $request->user()->hasPermission('users.manage'), 403);
        $validated = $request->validate(['business_use' => ['required', 'string', 'min:20', 'max:2000']]);

        $created = DB::transaction(function () use ($tenant, $request, $validated): bool {
            Tenant::query()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $pending = TenantSmsRequest::query()->where('tenant_id', $tenant->id)->where('status', 'pending')->lockForUpdate()->exists();
            if ($pending) {
                return false;
            }
            $account = TenantSmsAccount::query()->where('tenant_id', $tenant->id)->first();
            if ($account?->status === 'active') {
                return false;
            }
            TenantSmsRequest::query()->create([
                'tenant_id' => $tenant->id,
                'requested_by' => $request->user()->id,
                'status' => 'pending',
                'business_use' => $validated['business_use'],
            ]);

            return true;
        });

        return back()->with($created ? 'success' : 'error', $created
            ? 'SMS activation request submitted for platform review.'
            : 'An SMS request is already pending, or SMS is already active.');
    }

    public function contacts(Request $request): View
    {
        $tenant = TenantContext::getTenant();
        abort_if(! $tenant, 403);
        $query = SmsContact::query()->where('account_type', 'tenant')->where('tenant_id', $tenant->id);
        $search = trim((string) $request->query('q', ''));
        if ($search !== '') {
            $query->where(fn ($builder) => $builder->where('name', 'like', '%'.$search.'%')->orWhere('phone_e164', 'like', '%'.$search.'%')->orWhere('group_name', 'like', '%'.$search.'%'));
        }
        $contacts = $query->orderBy('name')->paginate(30)->withQueryString();

        return view('tenant.sms.contacts', compact('tenant', 'contacts', 'search'));
    }

    public function storeContact(Request $request): RedirectResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if(! $tenant, 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'phone_e164' => ['required', 'regex:/^\+[1-9]\d{7,14}$/', 'max:20'],
            'group_name' => ['nullable', 'string', 'max:100'],
            'company' => ['nullable', 'string', 'max:160'],
            'account_number' => ['nullable', 'string', 'max:100'],
            'consent_purpose' => ['required', 'in:transactional,marketing,both'],
            'consent_source' => ['required', 'string', 'max:160'],
            'consent_reference' => ['nullable', 'string', 'max:255'],
            'consent_confirmed' => ['accepted'],
        ]);
        $existing = SmsContact::query()->where('tenant_id', $tenant->id)->where('phone_e164', $data['phone_e164'])->first();
        if ($existing) {
            return back()->withErrors(['phone_e164' => 'This number is already in the tenant contact list.'])->withInput();
        }

        SmsContact::query()->create([
            'account_type' => 'tenant',
            'tenant_id' => $tenant->id,
            'name' => $data['name'],
            'phone_e164' => $data['phone_e164'],
            'group_name' => $data['group_name'] ?? null,
            'attributes' => array_filter(['company' => $data['company'] ?? null, 'account_number' => $data['account_number'] ?? null]),
            'consent_status' => 'opted_in',
            'consent_purpose' => $data['consent_purpose'],
            'consent_source' => $data['consent_source'],
            'consent_reference' => $data['consent_reference'] ?? null,
            'consented_at' => now(),
        ]);

        return back()->with('success', 'Contact added with the recorded consent information.');
    }

    public function importContacts(Request $request): RedirectResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if(! $tenant, 403);
        $data = $request->validate([
            'csv_file' => ['required', 'file', 'mimes:csv,txt', 'max:2048'],
            'consent_confirmed' => ['accepted'],
            'consent_purpose' => ['required', 'in:transactional,marketing,both'],
            'consent_source' => ['required', 'string', 'max:160'],
        ]);
        $stream = fopen($data['csv_file']->getRealPath(), 'rb');
        abort_if(! $stream, 422, 'Unable to read the CSV file.');
        $headers = fgetcsv($stream);
        $headers = array_map(fn ($header): string => strtolower(trim((string) $header)), $headers ?: []);
        $nameIndex = array_search('name', $headers, true);
        $phoneIndex = array_search('phone_e164', $headers, true);
        abort_if($nameIndex === false || $phoneIndex === false, 422, 'CSV must include name and phone_e164 columns.');
        $added = 0;
        while (($row = fgetcsv($stream)) !== false) {
            $name = trim((string) ($row[$nameIndex] ?? ''));
            $phone = trim((string) ($row[$phoneIndex] ?? ''));
            if ($name === '' || ! preg_match('/^\+[1-9]\d{7,14}$/', $phone)) {
                continue;
            }
            $exists = SmsContact::query()->where('tenant_id', $tenant->id)->where('phone_e164', $phone)->exists();
            if ($exists) {
                continue;
            }
            $get = fn (string $key): ?string => ($index = array_search($key, $headers, true)) === false ? null : (trim((string) ($row[$index] ?? '')) ?: null);
            SmsContact::query()->create([
                'account_type' => 'tenant', 'tenant_id' => $tenant->id, 'name' => $name, 'phone_e164' => $phone,
                'group_name' => $get('group_name'),
                'attributes' => array_filter(['company' => $get('company'), 'account_number' => $get('account_number')]),
                'consent_status' => 'opted_in', 'consent_purpose' => $data['consent_purpose'],
                'consent_source' => $data['consent_source'], 'consented_at' => now(),
            ]);
            $added++;
        }
        fclose($stream);

        return back()->with('success', "Imported {$added} new consented contact(s). Existing and invalid numbers were skipped.");
    }

    public function createCampaign(): View
    {
        $tenant = TenantContext::getTenant();
        abort_if(! $tenant, 403);
        $account = TenantSmsAccount::query()->where('tenant_id', $tenant->id)->first();
        abort_unless($account?->status === 'active', 403, 'SMS must be activated by the platform before creating campaigns.');
        $contacts = SmsContact::query()->where('tenant_id', $tenant->id)->where('consent_status', 'opted_in')->orderBy('name')->get();

        $submissionKey = (string) Str::uuid();

        return view('tenant.sms.campaign-create', compact('tenant', 'contacts', 'submissionKey'));
    }

    public function storeCampaign(Request $request, SmsCampaignService $campaigns): RedirectResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if(! $tenant, 403);
        $account = TenantSmsAccount::query()->where('tenant_id', $tenant->id)->where('status', 'active')->first();
        abort_unless($account && ($account->messaging_service_sid || $account->sender_number), 403, 'The platform has not configured an approved SMS sender yet.');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'purpose' => ['required', 'in:transactional,marketing'],
            'body' => ['required', 'string', 'max:1600'],
            'idempotency_key' => ['required', 'uuid'],
            'contact_ids' => ['required', 'array', 'min:1', 'max:1000'],
            'contact_ids.*' => ['required', 'integer'],
        ]);
        $campaign = $campaigns->create('tenant', $tenant->id, $request->user()->id, $data['name'], $data['purpose'], $data['body'], $data['contact_ids'], $data['idempotency_key']);

        return redirect()->route('tenant.sms.campaigns.show', $campaign)->with('success', 'Campaign queued. Credits are reserved and will be captured only after Twilio accepts a message.');
    }

    public function showCampaign(SmsCampaign $campaign): View
    {
        $tenant = TenantContext::getTenant();
        abort_if(! $tenant, 403);
        abort_unless($campaign->scope === 'tenant' && (int) $campaign->tenant_id === $tenant->id, 404);
        $campaign->load(['recipients' => fn ($query) => $query->orderBy('id')]);

        return view('tenant.sms.campaign-show', compact('tenant', 'campaign'));
    }
}
