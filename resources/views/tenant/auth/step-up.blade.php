@extends('layouts.auth')

@section('title', 'Confirm Sensitive Action')

@section('content')
<h1 class="ath-heading">Confirm Identity</h1>
<p class="ath-subhead">
    @if($hasTotp)
        Enter your password and current authenticator code. This confirmation is valid for five minutes.
    @else
        Enter your password to confirm this change. This confirmation is valid for five minutes.
    @endif
</p>

<form method="post" action="{{ route('tenant.step-up.store') }}">
    @csrf

    <x-input
        type="password"
        name="password"
        id="password"
        label="Current Password"
        leadingIcon="bi-lock"
        autocomplete="current-password"
        :required="true"
        :autofocus="true"
    />

    @if($hasTotp)
        <x-input
            type="text"
            name="code"
            id="code"
            label="6-digit Authenticator Code"
            leadingIcon="bi-key"
            inputmode="numeric"
            autocomplete="one-time-code"
            pattern="[0-9]{6}"
            maxlength="6"
            :required="true"
        />
    @endif

    <button type="submit" class="ath-submit">
        <i class="bi bi-shield-check" style="font-size:17px;"></i>
        <span>Confirm Identity</span>
    </button>
</form>
@endsection
