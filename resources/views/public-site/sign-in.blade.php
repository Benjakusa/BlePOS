<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#ffffff">
    <title>Sign in to sangoPOS</title>
    <style>
        * { box-sizing: border-box; }
        html, body { min-height: 100%; margin: 0; }
        body { min-height: 100vh; background: #fff; color: #102345; font-family: Inter, Arial, sans-serif; }
        .signin-page { display: flex; min-height: 100vh; align-items: center; justify-content: center; flex-direction: column; padding: 32px 20px; }
        .signin-card { width: min(100%, 620px); padding: 38px; border: 1px solid #e1e8f0; border-radius: 16px; background: #fff; box-shadow: 0 18px 54px rgba(16, 35, 69, .1); }
        .signin-brand { display: flex; align-items: center; justify-content: center; gap: 10px; margin-bottom: 30px; color: #102345; font-size: 22px; font-weight: 800; text-decoration: none; }
        .signin-brand img { width: 48px; height: 48px; object-fit: contain; }
        .signin-brand-sango { font-weight: 400; text-transform: lowercase; }
        .signin-brand-pos { color: #ff0000; font-weight: 800; text-transform: uppercase; text-shadow: 0 1px 1px rgba(16, 35, 69, .65); }
        h1 { margin: 0 0 10px; color: #102345; font-size: clamp(25px, 6vw, 31px); line-height: 1.2; text-align: center; }
        .signin-intro { margin: 0 0 28px; color: #627086; line-height: 1.6; text-align: center; }
        .signin-options { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; }
        .signin-option { display: flex; min-height: 174px; flex-direction: column; align-items: center; justify-content: center; gap: 12px; padding: 22px 16px; border: 1px solid #d7e2ee; border-radius: 12px; background: #fbfdff; color: #102345; text-align: center; text-decoration: none; transition: border-color .18s ease, background .18s ease, box-shadow .18s ease, transform .18s ease; }
        .signin-option:hover, .signin-option:focus-visible { transform: translateY(-2px); border-color: #0ea5e9; background: #f4fbff; box-shadow: 0 8px 20px rgba(14, 165, 233, .1); outline: none; }
        .signin-option:focus-visible { outline: 3px solid rgba(14, 165, 233, .28); outline-offset: 3px; }
        .signin-option-copy { display: block; }
        .signin-option strong { display: block; margin-bottom: 6px; font-size: 17px; }
        .signin-option small { color: #627086; font-size: 13px; line-height: 1.5; }
        .signin-icon { display: grid; width: 68px; height: 68px; place-items: center; color: #102f62; }
        .signin-icon svg { width: 50px; height: 50px; }
        .signin-arrow { color: #0ea5e9; font-size: 22px; line-height: 1; }
        .signin-back { display: inline-flex; align-items: center; justify-content: center; margin-top: 22px; padding: 11px 18px; border: 1px solid #d7e2ee; border-radius: 8px; background: #fff; color: #456078; font-size: 15px; font-weight: 600; text-decoration: none; }
        .signin-back:hover, .signin-back:focus-visible { color: #0284c7; text-decoration: underline; }
        @media (max-width: 520px) { .signin-page { padding: 22px 16px; } .signin-card { padding: 28px 22px; } .signin-options { grid-template-columns: 1fr; } .signin-option { min-height: 145px; } }
        @media (prefers-reduced-motion: reduce) { *, *::before, *::after { transition-duration: .01ms !important; } }
    </style>
</head>
<body>
    <main class="signin-page">
        <section class="signin-card" aria-labelledby="signin-title">
            <a class="signin-brand" href="{{ route('home') }}" aria-label="sangoPOS home">
                <img src="{{ asset('Assets/Logo blue.png') }}" alt="">
                <span><span class="signin-brand-sango">sango</span><span class="signin-brand-pos">POS</span></span>
            </a>
            <h1 id="signin-title">Choose your sign-in</h1>
            <p class="signin-intro">Select the account type you use to continue.</p>
            <div class="signin-options">
                <a class="signin-option" href="{{ route('tenant.login', ['intro' => 1]) }}">
                    <span class="signin-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M4 21h16M6 21V4h12v17M9 8h2m2 0h2m-6 4h2m2 0h2m-6 4h2m2 0h2M10 21v-3h4v3"/></svg>
                    </span>
                    <span class="signin-option-copy"><strong>Tenant</strong><small>Sign in to your business workspace</small></span>
                    <span class="signin-arrow" aria-hidden="true">&rsaquo;</span>
                </a>
                <a class="signin-option" href="{{ route('platform.login', ['intro' => 1]) }}">
                    <span class="signin-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 9h18M8 4v5m-2 4h4v4H6zm8 0h4m-4 4h4"/></svg>
                    </span>
                    <span class="signin-option-copy"><strong>Admin</strong><small>Sign in to the sangoPOS platform console</small></span>
                    <span class="signin-arrow" aria-hidden="true">&rsaquo;</span>
                </a>
            </div>
        </section>
        <a class="signin-back" href="{{ route('home') }}">&larr; Back to website</a>
    </main>
</body>
</html>
