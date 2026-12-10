@extends('platform.layout')

@section('title', 'Platform SMS Contacts')

@section('content')
<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;"><div><h1 style="margin:0;font-size:24px;">Platform SMS Contacts</h1><p style="margin:6px 0 0;color:#64748b;">Platform audiences are kept separate from every tenant contact list.</p></div><a class="btn btn-secondary" href="{{ route('platform.sms.index') }}">SMS management</a></div>
@if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
<section class="panel" style="padding:18px;margin-bottom:16px;"><form method="POST" action="{{ route('platform.sms.contacts.store') }}" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px;">@csrf
<label>Name<input name="name" required maxlength="160"></label><label>Phone (E.164)<input name="phone_e164" required placeholder="+2547XXXXXXXX"></label><label>Consent type<select name="consent_purpose"><option value="transactional">Transactional</option><option value="marketing">Marketing</option><option value="both">Both</option></select></label><label>Consent source<input name="consent_source" required maxlength="160"></label><label style="display:flex;align-items:center;gap:8px;"><input type="checkbox" name="consent_confirmed" value="1" required style="width:auto;">Consent is recorded</label><div><button class="btn">Add platform contact</button></div></form></section>
<section class="panel" style="padding:18px;"><div style="overflow:auto;"><table class="table"><thead><tr><th>Name</th><th>Phone</th><th>Consent</th><th>Purpose</th><th>Source</th></tr></thead><tbody>@forelse($contacts as $contact)<tr><td>{{ $contact->name }}</td><td>{{ $contact->phone_e164 }}</td><td>{{ ucfirst($contact->consent_status) }}</td><td>{{ $contact->consent_purpose }}</td><td>{{ $contact->consent_source }}</td></tr>@empty<tr><td colspan="5">No platform contacts.</td></tr>@endforelse</tbody></table></div>{{ $contacts->links() }}</section>
@endsection
