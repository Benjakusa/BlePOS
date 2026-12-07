@extends('layouts.auth')

@section('title', 'Continuing Tenant Onboarding')

@section('content')
<h1 class="ath-heading">Identity confirmed</h1>
<p class="ath-subhead">Continuing tenant onboarding now…</p>

<form method="post" action="{{ $action }}" id="continue-tenant-onboarding">
    @csrf
    @if($method !== 'POST')
        @method($method)
    @endif
    @foreach($fields as $field)
        <input type="hidden" name="{{ $field['name'] }}" value="{{ $field['value'] }}">
    @endforeach
    <button type="submit" class="ath-submit">Continue provisioning</button>
</form>

<script nonce="{{ request()->attributes->get('csp_nonce') }}">
    document.getElementById('continue-tenant-onboarding')?.requestSubmit();
</script>
@endsection
