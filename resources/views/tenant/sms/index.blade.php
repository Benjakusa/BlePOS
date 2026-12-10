@extends('tenant.layout')

@section('title', 'SMS Messaging')

@section('content')
<div style="display:flex;align-items:flex-start;justify-content:space-between;gap:16px;margin-bottom:20px;flex-wrap:wrap;">
    <div><h1 style="margin:0;font-size:24px;">SMS Messaging</h1><p style="margin:6px 0 0;color:#64748b;">Request SMS access, manage consented contacts and send service updates to your clients.</p></div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;"><a class="btn btn-secondary" href="{{ route('tenant.sms.contacts') }}">Contacts</a>@if($account?->status === 'active' && ($account->sender_number || $account->messaging_service_sid))<a class="btn" href="{{ route('tenant.sms.campaigns.create') }}">New campaign</a>@endif</div>
</div>

@if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
@if(session('error'))<div class="alert alert-warning">{{ session('error') }}</div>@endif

<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;margin-bottom:18px;">
    @foreach([['Service status', $account?->status ? ucfirst($account->status) : 'Not requested'], ['Available segments', number_format($wallet?->available_segments ?? 0)], ['Reserved segments', number_format($wallet?->reserved_segments ?? 0)], ['Contacts', number_format($contactsCount)], ['Messages delivered', number_format($stats->delivered_count ?? 0)]] as [$label, $value])
        <div class="panel" style="padding:16px;"><div style="font-size:12px;color:#64748b;">{{ $label }}</div><div style="font-size:21px;font-weight:700;margin-top:6px;">{{ $value }}</div></div>
    @endforeach
</div>

<section class="panel" style="padding:18px;margin-bottom:18px;">
    <h2 style="margin:0 0 8px;font-size:17px;">SMS service</h2>
    @if($account?->status === 'active')
        <p style="margin:0;color:#475569;">Your Twilio subaccount is active. Sender: <strong>{{ $account->messaging_service_sid ?: ($account->sender_number ?: 'Awaiting platform sender configuration') }}</strong></p>
        @if(!$account->messaging_service_sid && !$account->sender_number)<p style="margin:8px 0 0;color:#9a6700;">The platform must assign an approved Messaging Service or sender before campaigns can send.</p>@endif
    @elseif($latestRequest?->status === 'pending')
        <p style="margin:0;color:#475569;">Your activation request is waiting for platform review.</p>
    @elseif($latestRequest?->status === 'rejected')
        <p style="margin:0;color:#b42318;">The latest request was rejected: {{ $latestRequest->review_note }}</p>
    @else
        <p style="margin:0 0 14px;color:#475569;">Request activation. The platform reviews your use case and provisions a dedicated Twilio account for your tenant.</p>
        <form method="POST" action="{{ route('tenant.sms.request') }}" style="display:grid;gap:10px;max-width:760px;">@csrf
            <label>How will you use SMS?<textarea name="business_use" rows="3" required minlength="20" maxlength="2000" placeholder="For example: membership expiry reminders and payment receipts.">{{ old('business_use') }}</textarea></label>
            @error('business_use')<small style="color:#b42318;">{{ $message }}</small>@enderror
            <button class="btn" type="submit">Request SMS activation</button>
        </form>
    @endif
</section>

<section class="panel" style="padding:18px;margin-bottom:18px;">
    <h2 style="margin:0 0 6px;font-size:17px;">Automatic service messages</h2>
    <p style="margin:0 0 14px;color:#64748b;font-size:13px;">Enable event-based transactional texts. Each recipient must already be an opted-in contact and the SMS wallet must have enough segments.</p>
    @php
        $smsAutomationDefaults = [
            'gym_membership_expiring' => ['Gym membership expiry', 'Hi {{name}}, your membership expires on {{expiry_date}}. Contact us to renew.', 3],
            'parcel_received' => ['Parcel received', 'Hi {{name}}, parcel {{tracking_number}} has been received. We will notify you when it reaches {{arrival_office}}.', 0],
            'parcel_arrived' => ['Parcel arrived', 'Hi {{name}}, parcel {{tracking_number}} is ready for pickup at {{arrival_office}}.', 0],
        ];
    @endphp
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(270px,1fr));gap:12px;">
        @foreach($smsAutomationDefaults as $eventKey => [$label, $defaultBody, $defaultDays])
            @php($automation = $automations->get($eventKey))
            <form method="POST" action="{{ route('tenant.sms.automations.update', $eventKey) }}" style="border:1px solid #e2e8f0;border-radius:10px;padding:13px;display:grid;gap:9px;">@csrf @method('PUT')
                <strong>{{ $label }}</strong>
                @if($eventKey === 'gym_membership_expiring')<label>Remind this many days before<input type="number" name="days_before" min="0" max="30" value="{{ old('days_before', $automation?->days_before ?? $defaultDays) }}"></label>@endif
                <label>Message template<textarea name="message_template" rows="3" maxlength="1600" required>{{ old('message_template', $automation?->message_template ?? $defaultBody) }}</textarea></label>
                <small style="color:#64748b;">Placeholders: name, first_name, company, account_number{{ $eventKey === 'gym_membership_expiring' ? ', expiry_date' : ', tracking_number, arrival_office' }}.</small>
                <label style="display:flex;gap:8px;align-items:center;"><input type="checkbox" name="is_active" value="1" @checked(old('is_active', $automation?->is_active ?? false)) style="width:auto;">Automation enabled</label>
                <button class="btn btn-secondary">Save automation</button>
            </form>
        @endforeach
    </div>
</section>

<section class="panel" style="padding:18px;">
    <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:12px;"><h2 style="margin:0;font-size:17px;">Recent campaigns</h2><span style="color:#64748b;font-size:13px;">Sent: {{ number_format($stats->sent_count ?? 0) }} · Pending: {{ number_format($stats->pending_count ?? 0) }} · Failed / review: {{ number_format($stats->failed_count ?? 0) }}</span></div>
    @if($campaigns->count())
        <div style="overflow:auto;"><table class="table"><thead><tr><th>Campaign</th><th>Status</th><th>Recipients</th><th>Segments</th><th>Created</th></tr></thead><tbody>
        @foreach($campaigns as $campaign)<tr><td><a href="{{ route('tenant.sms.campaigns.show', $campaign) }}">{{ $campaign->name }}</a></td><td>{{ str_replace('_', ' ', ucfirst($campaign->status)) }}</td><td>{{ number_format($campaign->recipient_count) }}</td><td>{{ number_format($campaign->estimated_segments) }}</td><td>{{ $campaign->created_at->format('Y-m-d H:i') }}</td></tr>@endforeach
        </tbody></table></div>{{ $campaigns->links() }}
    @else<p style="margin:0;color:#64748b;">No campaigns yet.</p>@endif
</section>
@endsection
