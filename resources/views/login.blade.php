<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign in · CorrelateOps</title>
    <link rel="stylesheet" href="{{ route('correlateops.dashboard.asset', ['asset' => 'dashboard.css'], false) }}">
</head>
<body class="login">
    <svg class="pulse" viewBox="0 0 1440 240" preserveAspectRatio="none" aria-hidden="true">
        <path d="M0 128h110l12-15 12 15h46l18-75 30 134 16-59h58l12-16 12 16h767l12-16 12 16h50l20-90 31 168 20-78h55l13-16 13 16h121" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/>
    </svg>
    <main>
        <div class="brand">
            @include('correlateops::logo')
            CorrelateOps
        </div>
        <form method="post" action="{{ route('correlateops.dashboard.authenticate', \CorrelateOps\LaravelPhp\Dashboard\DashboardLocation::eventLogin(request()->query()), false) }}">
            @csrf
            <h1>Sign in</h1>
            <p>Use your dashboard admin account.</p>
            @isset($error)
                <p class="login-error" role="alert">{{ $error }}</p>
            @endisset
            <label for="email">Email address</label>
            <input id="email" name="email" type="email" autocomplete="username" spellcheck="false" maxlength="254" value="{{ $email ?? '' }}" required>
            <label for="password">Password</label>
            <input id="password" name="password" type="password" autocomplete="current-password" required>
            <button type="submit">Sign in <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 12h16m-6-6 6 6-6 6"/></svg></button>
        </form>
    </main>
</body>
</html>
