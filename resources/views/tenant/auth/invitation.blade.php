<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Set up your sangoPOS account</title>
    <style>
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; background: #f4f4f5; color: #17251e; font: 16px system-ui, sans-serif; }
        main { width: min(420px, calc(100% - 32px)); padding: 32px; border-radius: 16px; background: #fff; box-shadow: 0 16px 50px #163d2618; }
        label { display: block; margin: 16px 0 6px; font-weight: 600; }
        input { width: 100%; box-sizing: border-box; padding: 12px; border: 1px solid #cad5ce; border-radius: 8px; }
        button { width: 100%; margin-top: 22px; padding: 12px; border: 0; border-radius: 8px; background: #16834b; color: #fff; font-weight: 700; cursor: pointer; }
        .error { color: #b42318; }
    </style>
</head>
<body>
<main>
    <h1>Set up your account</h1>
    <p>Create a password for {{ $email }}.</p>
    @if($errors->any()) <p class="error">{{ $errors->first() }}</p> @endif
    <form method="post" action="{{ route('tenant.invitation.accept.store') }}">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">
        <input type="hidden" name="email" value="{{ $email }}">
        <label for="password">New password</label>
        <input id="password" name="password" type="password" required autocomplete="new-password">
        <label for="password_confirmation">Confirm password</label>
        <input id="password_confirmation" name="password_confirmation" type="password" required autocomplete="new-password">
        <button type="submit">Set password</button>
    </form>
</main>
</body>
</html>
