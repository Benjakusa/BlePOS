@extends('tenant.layout')

@section('title', 'New SMS Campaign')

@section('content')
<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:18px;"><div><h1 style="margin:0;font-size:24px;">New SMS Campaign</h1><p style="margin:6px 0 0;color:#64748b;">Segments are estimated per personalized message. Credits are reserved before queueing.</p></div><a class="btn btn-secondary" href="{{ route('tenant.sms.index') }}">Back</a></div>
<section class="panel" style="padding:20px;max-width:900px;">
<form method="POST" action="{{ route('tenant.sms.campaigns.store') }}" style="display:grid;gap:12px;">@csrf<input type="hidden" name="idempotency_key" value="{{ $submissionKey }}">
    <label>Campaign name<input name="name" maxlength="160" required value="{{ old('name') }}"></label>
    <label>Message type<select name="purpose" required><option value="transactional">Transactional (receipts, arrival or expiry alerts)</option><option value="marketing">Marketing (only contacts with marketing consent)</option></select></label>
    <label>Message<textarea name="body" rows="5" maxlength="1600" required placeholder="Hello {{ '{{name}}' }}, your membership expires soon.">{{ old('body') }}</textarea></label>
    <p style="margin:-6px 0 0;color:#64748b;font-size:12px;">Allowed placeholders: <code>{{ '{{name}}' }}</code>, <code>{{ '{{first_name}}' }}</code>, <code>{{ '{{company}}' }}</code>, <code>{{ '{{account_number}}' }}</code>.</p>
    <fieldset style="border:1px solid #d0d5dd;border-radius:8px;padding:12px;max-height:280px;overflow:auto;"><legend>Recipients with consent</legend>
        @forelse($contacts as $contact)<label style="display:flex;gap:8px;align-items:center;padding:5px;"><input type="checkbox" name="contact_ids[]" value="{{ $contact->id }}" style="width:auto;">{{ $contact->name }} · {{ $contact->phone_e164 }} · {{ $contact->consent_purpose }}</label>@empty<p>No opted-in contacts. Add contacts and record their consent first.</p>@endforelse
    </fieldset>
    @if($errors->any())<div style="color:#b42318;font-size:13px;">{{ $errors->first() }}</div>@endif
    <button class="btn" type="submit">Queue campaign</button>
</form></section>
@endsection
