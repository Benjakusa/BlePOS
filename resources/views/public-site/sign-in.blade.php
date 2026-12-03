<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#ffffff">
    <title>Sign in to SangoPOS</title>
    <style>
        * { box-sizing: border-box; }
        html, body { min-height: 100%; margin: 0; }
        body { min-height: 100vh; background: #fff; color: #102345; font-family: Inter, Arial, sans-serif; }
        .signin-page { display: flex; min-height: 100vh; align-items: center; justify-content: center; flex-direction: column; padding: 32px 20px; }
        .signin-card { width: min(100%, 460px); padding: 38px; border: 1px solid #e1e8f0; border-radius: 14px; background: #fff; box-shadow: 0 18px 54px rgba(16, 35, 69, .1); }
        .signin-brand { display: flex; align-items: center; justify-content: center; gap: 10px; margin-bottom: 30px; color: #102345; font-size: 22px; font-weight: 800; text-decoration: none; }
        .signin-brand img { width: 48px; height: 48px; object-fit: contain; }
        .signin-brand-pos { color: #ffeb00; text-shadow: 0 1px 1px rgba(16, 35, 69, .65); }
        h1 { margin: 0 0 10px; color: #102345; font-size: clamp(25px, 6vw, 31px); line-height: 1.2; text-align: center; }
        .signin-intro { margin: 0 0 28px; color: #627086; line-height: 1.6; text-align: center; }
        .signin-options { display: grid; gap: 14px; }
        .signin-option { display: flex; min-height: 76px; align-items: center; justify-content: space-between; gap: 16px; padding: 16px 18px; border: 1px solid #d7e2ee; border-radius: 9px; color: #102345; text-decoration: none; transition: border-color .18s ease, background .18s ease, transform .18s ease; }
        .signin-option:hover, .signin-option:focus-visible { transform: translateY(-2px); border-color: #0ea5e9; background: #f4fbff; outline: none; }
        .signin-option strong { display: block; margin-bottom: 4px; font-size: 17px; }
        .signin-option small { color: #627086; font-size: 13px; }
        .signin-arrow { color: #0ea5e9; font-size: 24px; line-height: 1; }
        .signin-back { display: inline-flex; align-items: center; justify-content: center; margin-top: 22px; padding: 11px 18px; border: 1px solid #d7e2ee; border-radius: 8px; background: #fff; color: #456078; font-size: 15px; font-weight: 600; text-decoration: none; }
        .signin-back:hover, .signin-back:focus-visible { color: #0284c7; text-decoration: underline; }
        @media (max-width: 480px) { .signin-page { padding: 22px 16px; } .signin-card { padding: 28px 22px; } }
        @media (prefers-reduced-motion: reduce) { *, *::before, *::after { transition-duration: .01ms !important; } }
    </style>
</head>
<body>
    <main class="signin-page">
        <section class="signin-card" aria-labelledby="signin-title">
            <a class="signin-brand" href="{{ route('home') }}" aria-label="SangoPOS home">
                <img src="{{ asset('Assets/Logo blue.png') }}" alt="">
                <span>Sango<span class="signin-brand-pos">POS</span></span>
            </a>
            <h1 id="signin-title">Choose your sign-in</h1>
            <p class="signin-intro">Select the account type you use to continue.</p>
            <div class="signin-options">
                <a class="signin-option" href="{{ route('tenant.login', ['intro' => 1]) }}">
                    <span><strong>Tenant</strong><small>Sign in to your business workspace</small></span>
                    <span class="signin-arrow" aria-hidden="true">&rsaquo;</span>
                </a>
                <a class="signin-option" href="{{ route('platform.login', ['intro' => 1]) }}">
                    <span><strong>Admin</strong><small>Sign in to the SangoPOS platform console</small></span>
                    <span class="signin-arrow" aria-hidden="true">&rsaquo;</span>
                </a>
            </div>
        </section>
        <a class="signin-back" href="{{ route('home') }}">&larr; Back to website</a>
    </main>
</body>
</html>
