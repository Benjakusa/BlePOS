@extends('layouts.auth')

@section('title', 'Change Your Password')

@section('content')
<h1 class="ath-heading">Change your password</h1>
<p class="ath-subhead">This is your one-time onboarding password. Set a new password before continuing.</p>

<form method="post" action="{{ route('tenant.password.change.store') }}">
    @csrf

    <x-input type="password" name="current_password" id="current_password" label="One-time password" autocomplete="current-password" :required="true" :autofocus="true" />
    <x-input type="password" name="password" id="password" label="New password" autocomplete="new-password" :required="true" />
    <x-input type="password" name="password_confirmation" id="password_confirmation" label="Confirm new password" autocomplete="new-password" :required="true" />

    <p style="font-size:12px;color:#64748B;margin:0 0 20px;">Use at least 12 characters with uppercase, lowercase, a number, and a symbol.</p>

    <button type="submit" class="ath-submit"><i class="bi bi-check-lg"></i><span>Change Password</span></button>
</form>
@endsection
