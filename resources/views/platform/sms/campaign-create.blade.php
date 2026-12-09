@extends('platform.layout')

@section('title', 'New Platform SMS Campaign')

@section('content')
<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:18px;"><div><h1 style="margin:0;font-size:24px;">New Platform SMS Campaign</h1><p style="margin:6px 0 0;color:#64748b;">Platform messages use parent account resources and never touch tenant wallets.</p></div><a class="btn btn-secondary" href="{{ route('platform.sms.index') }}">Back</a></div>
<section class="panel" style="padding:20px;max-width:900px;"><form method="POST" action="{{ route('platform.sms.campaigns.store') }}" style="display:grid;gap:12px;">@csrf<input type="hidden" name="idempotency_key" value="{{ $submissionKey }}">
<label>Name<input name="name" required maxlength="160"></label><label>Purpose<select name="purpose"><option value="transactional">Transactional</option><option value="marketing">Marketing</option></select></label>
<label>Message<textarea name="body" rows="5" maxlength="1600" required></textarea></label><p style="margin:0;color:#64748b;font-size:12px;">Placeholders: {{ '{{name}}' }}, {{ '{{first_name}}' }}, {{ '{{company}}' }}, {{ '{{account_number}}' }}.</p>
<fieldset style="border:1px solid #d0d5dd;border-radius:8px;padding:12px;max-height:280px;overflow:auto;"><legend>Consented platform contacts</legend>@forelse($contacts as $contact)<label style="display:flex;gap:8px;align-items:center;padding:5px;"><input type="checkbox" name="contact_ids[]" value="{{ $contact->id }}" style="width:auto;">{{ $contact->name }} · {{ $contact->phone_e164 }} · {{ $contact->consent_purpose }}</label>@empty<p>No opted-in platform contacts.</p>@endforelse</fieldset>
@if($errors->any())<div style="color:#b42318;">{{ $errors->first() }}</div>@endif<button class="btn">Queue platform campaign</button></form></section>
@endsection
