@extends('public-site.layout')
@section('title', 'Sign in to SangoPOS')
@section('content')
@include('public-site.partials.page-title', ['pageTitle' => 'Sign in'])
<main>
    <section class="sango-signin-choice-section">
        <div class="auto-container">
            <div class="sec-title centered">
                <div class="title">WELCOME BACK</div>
                <h2>Choose your sign-in portal</h2>
                <div class="text">Select the account type you use to continue.</div>
            </div>
            <div class="row clearfix justify-content-center">
                <div class="col-lg-5 col-md-6 col-sm-12">
                    <a class="sango-signin-choice" href="{{ route('tenant.login') }}" aria-label="Continue to tenant sign in">
                        <span class="sango-signin-choice-icon fa fa-building" aria-hidden="true"></span>
                        <h3>Tenant</h3>
                        <p>Sign in to your business workspace.</p>
                        <span class="theme-btn btn-style-one"><span class="txt">Tenant sign in</span></span>
                    </a>
                </div>
                <div class="col-lg-5 col-md-6 col-sm-12">
                    <a class="sango-signin-choice" href="{{ route('platform.login') }}" aria-label="Continue to admin sign in">
                        <span class="sango-signin-choice-icon fa fa-shield" aria-hidden="true"></span>
                        <h3>Admin</h3>
                        <p>Sign in to the SangoPOS platform console.</p>
                        <span class="theme-btn btn-style-two"><span class="txt">Admin sign in</span></span>
                    </a>
                </div>
            </div>
        </div>
    </section>
</main>
@endsection
