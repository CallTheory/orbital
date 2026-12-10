@php
    /** @var \App\Models\User $user */
    $brand = config('app.name');
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Set your password — {{ $brand }}</title>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; background: #f9fafb; margin: 0; padding: 32px 16px; color: #1f2937; }
        .card { max-width: 480px; margin: 0 auto; background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; padding: 32px; box-shadow: 0 1px 2px rgba(0,0,0,.04); }
        .logo { display: block; max-height: 40px; max-width: 200px; margin: 0 0 1.5rem; }
        h1 { color: #111827; font-size: 1.5rem; margin: 0 0 0.5rem; }
        .subtitle { color: #6b7280; font-size: 0.95rem; margin-bottom: 1.5rem; }
        label { display: block; font-size: 0.875rem; font-weight: 500; margin-top: 1rem; margin-bottom: 0.25rem; color: #374151; }
        input { width: 100%; padding: 0.6rem 0.8rem; border: 1px solid #d1d5db; border-radius: 6px; font-size: 1rem; box-sizing: border-box; }
        input:focus { outline: none; border-color: #2563eb; box-shadow: 0 0 0 3px rgba(37,99,235,.15); }
        input[readonly] { background: #f3f4f6; color: #6b7280; }
        button { margin-top: 1.5rem; width: 100%; padding: 0.75rem; background: #2563eb; color: #fff; border: 0; border-radius: 6px; font-size: 1rem; font-weight: 600; cursor: pointer; }
        button:hover { background: #1d4ed8; }
        .error { margin-top: 1rem; padding: 0.75rem 1rem; background: #fef2f2; border-left: 4px solid #ef4444; color: #7f1d1d; font-size: 0.875rem; }
        @media (prefers-color-scheme: dark) {
            body { background: #111827; color: #e5e7eb; }
            .card { background: #1f2937; border-color: #374151; }
            h1 { color: #f9fafb; }
            .subtitle, label { color: #d1d5db; }
            input { background: #111827; border-color: #4b5563; color: #f9fafb; }
            input[readonly] { background: #374151; color: #9ca3af; }
        }
    </style>
</head>
<body>
    <div class="card">
        @if ($logo = \App\Support\Branding::emailLogoUrl())
            <img class="logo" src="{{ $logo }}" alt="{{ $brand }}">
        @endif
        <h1>Welcome, {{ $user->name }}</h1>
        <p class="subtitle">Choose a password for your {{ $brand }} account.</p>

        @if ($errors->any())
            <div class="error">
                @foreach ($errors->all() as $error)
                    <div>{{ $error }}</div>
                @endforeach
            </div>
        @endif

        <form method="POST" action="{{ $action }}">
            @csrf
            <label for="email">Email</label>
            <input id="email" type="email" name="email" value="{{ $user->email }}" autocomplete="username" readonly>
            <label for="password">New password</label>
            <input id="password" type="password" name="password" autocomplete="new-password" required autofocus>
            <label for="password_confirmation">Confirm password</label>
            <input id="password_confirmation" type="password" name="password_confirmation" autocomplete="new-password" required>
            <button type="submit">Set password &amp; sign in</button>
        </form>
    </div>
</body>
</html>
