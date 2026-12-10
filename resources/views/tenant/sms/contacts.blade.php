@extends('tenant.layout')

@section('title', 'SMS Contacts')

@section('content')
<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:18px;"><div><h1 style="margin:0;font-size:24px;">SMS Contacts</h1><p style="margin:6px 0 0;color:#64748b;">Only contacts with recorded consent can receive campaigns. Imports do not establish consent.</p></div><a class="btn btn-secondary" href="{{ route('tenant.sms.index') }}">Back to SMS</a></div>
@if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:14px;margin-bottom:18px;">
<section class="panel" style="padding:18px;"><h2 style="font-size:17px;margin:0 0 12px;">Add contact</h2>
<form method="POST" action="{{ route('tenant.sms.contacts.store') }}" style="display:grid;gap:9px;">@csrf
    <label>Name<input name="name" maxlength="160" required value="{{ old('name') }}"></label>
    <label>Phone in E.164 format<input name="phone_e164" placeholder="+2547XXXXXXXX" required value="{{ old('phone_e164') }}"></label>
    <label>Group (optional)<input name="group_name" maxlength="100" value="{{ old('group_name') }}"></label>
    <label>Company<input name="company" maxlength="160" value="{{ old('company') }}"></label>
    <label>Account or member number<input name="account_number" maxlength="100" value="{{ old('account_number') }}"></label>
    <label>Consent purpose<select name="consent_purpose" required><option value="transactional">Transactional updates</option><option value="marketing">Marketing</option><option value="both">Both</option></select></label>
    <label>Consent source<input name="consent_source" placeholder="Signed form, member registration, etc." required maxlength="160"></label>
    <label>Evidence reference<input name="consent_reference" maxlength="255" placeholder="Optional form or record reference"></label>
    <label style="display:flex;gap:8px;align-items:flex-start;"><input type="checkbox" name="consent_confirmed" value="1" required style="width:auto;margin-top:4px;">I confirm this consent was collected and can be evidenced.</label>
    @if($errors->any())<div style="color:#b42318;font-size:13px;">{{ $errors->first() }}</div>@endif
    <button class="btn" type="submit">Save contact</button>
</form></section>
<section class="panel" style="padding:18px;"><h2 style="font-size:17px;margin:0 0 8px;">Import CSV</h2><p style="font-size:13px;color:#64748b;">CSV headers must include <code>name,phone_e164</code>. Optional columns: <code>group_name,company,account_number</code>. Numbers must already be E.164 formatted.</p>
<form method="POST" action="{{ route('tenant.sms.contacts.import') }}" enctype="multipart/form-data" style="display:grid;gap:10px;">@csrf
    <label>CSV file<input type="file" name="csv_file" accept=".csv,text/csv" required></label>
    <label>Consent purpose<select name="consent_purpose" required><option value="transactional">Transactional updates</option><option value="marketing">Marketing</option><option value="both">Both</option></select></label>
    <label>Consent source for these rows<input name="consent_source" required maxlength="160" placeholder="Member registration records, etc."></label>
    <label style="display:flex;gap:8px;align-items:flex-start;"><input type="checkbox" name="consent_confirmed" value="1" required style="width:auto;margin-top:4px;">I confirm the imported contacts have this consent and I can evidence it.</label>
    <button class="btn btn-secondary" type="submit">Import contacts</button>
</form></section></div>
<section class="panel" style="padding:18px;"><form method="GET" style="display:flex;gap:8px;margin-bottom:12px;"><input name="q" value="{{ $search }}" placeholder="Search name, phone or group"><button class="btn btn-secondary">Search</button></form>
<div style="overflow:auto;"><table class="table"><thead><tr><th>Name</th><th>Phone</th><th>Group</th><th>Consent</th><th>Purpose</th><th>Collected</th></tr></thead><tbody>@forelse($contacts as $contact)<tr><td>{{ $contact->name }}</td><td>{{ $contact->phone_e164 }}</td><td>{{ $contact->group_name ?: '—' }}</td><td>{{ str_replace('_',' ',ucfirst($contact->consent_status)) }}</td><td>{{ $contact->consent_purpose ?: '—' }}</td><td>{{ $contact->consented_at?->format('Y-m-d') ?: '—' }}</td></tr>@empty<tr><td colspan="6">No contacts found.</td></tr>@endforelse</tbody></table></div>{{ $contacts->links() }}</section>
@endsection
