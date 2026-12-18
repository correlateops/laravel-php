<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $heading ?? 'Change unavailable' }} · CorrelateOps</title>
    @if(app('router')->has('correlateops.dashboard.asset'))
        <link rel="stylesheet" href="{{ route('correlateops.dashboard.asset', ['asset' => 'dashboard.css'], false) }}">
    @endif
</head>
<body class="action-error">
    <main class="empty">
        @include('correlateops::logo')
        <h1>{{ $heading ?? 'Couldn’t save this change' }}</h1>
        <p role="alert" autofocus tabindex="-1">{{ $message }}</p>
        @if(app('router')->has('correlateops.dashboard.'.$section))
            @if(($status ?? null) === 409 && !empty($target))
                <p>Your change was not applied. The record may have been updated or removed.</p>
                <p><a href="{{ route('correlateops.dashboard.'.$section, $target, false) }}">Review the latest record</a> before trying again.</p>
            @endif
            <p><a href="{{ route('correlateops.dashboard.'.$section, [], false) }}">{{ $section === 'health' ? 'Open Capture health' : 'Return to '.ucfirst(str_replace('-', ' ', $section)) }}</a></p>
        @endif
    </main>
</body>
</html>
