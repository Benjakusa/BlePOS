<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Welcome') · SangoPOS</title>
    <link rel="icon" type="image/png" href="{{ asset('Assets/Logo blue.png') }}" data-theme-favicon data-light-href="{{ asset('Assets/Logo blue.png') }}" data-dark-href="{{ asset('Assets/Logo white.png') }}">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @if($showIntro ?? false)
        @vite(['resources/css/lake-loader.css', 'resources/js/lake-loader.js'])
    @endif
    @if(request()->boolean('intro'))
        <script>(() => { const cleanLoginUrl = new URL(window.location.href); cleanLoginUrl.searchParams.delete('intro'); window.history.replaceState({}, '', cleanLoginUrl); })();</script>
    @endif
    @stack('styles')


</head>
<body class="auth-page{{ ($showIntro ?? false) ? ' login-intro' : '' }}">
@if($showIntro ?? false)
    @include('partials.loader-lake')
@endif

<div class="ath-wrap" @if($showIntro ?? false) data-intro="1" @endif>
    {{-- LEFT: Login form --}}
    <div class="ath-form-side">
        <div class="ath-form-inner">
            <div class="ath-auth-card">
                <a class="ath-brand" href="{{ route('platform.login') }}" aria-label="SangoPOS sign in">
                    <span class="ath-brand-mark" aria-hidden="true"><x-brand-mark /></span>
                    <x-brand-name />
                </a>

                {{-- Flash alerts --}}
                @if(session('status'))
                    <div class="ath-alert info" role="alert">
                        <i class="bi bi-info-circle-fill"></i>
                        <span>{{ session('status') }}</span>
                    </div>
                @endif
                @if(session('success'))
                    <div class="ath-alert success" role="alert">
                        <i class="bi bi-check-circle-fill"></i>
                        <span>{{ session('success') }}</span>
                    </div>
                @endif
                @if(session('error'))
                    <div class="ath-alert danger" role="alert">
                        <i class="bi bi-exclamation-circle-fill"></i>
                        <span>{{ session('error') }}</span>
                    </div>
                @endif
                @if($errors->has('throttle'))
                    <div class="ath-alert danger" role="alert">
                        <i class="bi bi-shield-slash-fill"></i>
                        <span>{{ $errors->first('throttle') }}</span>
                    </div>
                @endif

                @yield('content')
            </div>
        </div>
    </div>

    {{-- RIGHT: Inset hero image card --}}
    <div class="ath-img-side" aria-hidden="true">
        <img src="{{ asset('Assets/login.jpg') }}" alt="SangoPOS workspace">
    </div>
</div>

@stack('scripts')
<script nonce="{{ request()->attributes->get('csp_nonce') }}">
(function () {
    'use strict';
    document.querySelectorAll('.ath-alert').forEach(function (el) {
        const dismissDelay = window.BleMotion?.duration('--delay-toast-dismiss') ?? 6000;
        const removeDelay = window.BleMotion?.duration('--dur-base') ?? 220;
        setTimeout(function () {
            el.classList.add('motion-closing');
            setTimeout(function () { el.remove(); }, removeDelay);
        }, dismissDelay);
    });
})();
</script>
</body>
</html>
