@php
    $link = static fn ($name, $params = []) => route('correlateops.dashboard.'.$name, $params, false);
    $ruleFilter = isset($filterRule) ? ['rule' => $filterRule->public_id] : [];
    $range = match ($section) {
        'alerts' => ['status' => $status] + $ruleFilter,
        'incidents' => ['status' => $status],
        'alert-rules' => isset($reportSelection) ? ['report' => $reportSelection] : [],
        'settings' => [],
        'health' => $inspectQueue ? ['queue' => 1] : [],
        default => ['hours' => $hours] + ($queryFilters ?? []),
    };
    $group = $fingerprint === null ? [] : ['fingerprint' => $fingerprint];
    if ($signalId !== null) $group = ['signalId' => $signalId];
    if ($alertId !== null) $group = ['alertId' => $alertId];
    if ($incidentId !== null) $group = ['incidentId' => $incidentId] + ($evidence ? ['view' => 'evidence'] : []);
    if ($group && $returnPage > 1) $group['from'] = $returnPage;
    if ($reviewTab) $group['view'] = 'review';
    $eventLink = static fn ($id) => $link('events', [
        'hours' => $hours, 'event' => $id,
        'origin' => ['screen' => $section, 'anchor' => $id] + $group + $range + ($page > 1 ? ['page' => $page] : []),
    ]);
    $back = $record['origin'] ?? null;
    $hasIssue = static fn ($action, $field) => ($incidentDraft['action'] ?? null) === $action && ($incidentDraft['field'] ?? null) === $field;
    $incidentValidation = static function ($action, $field, $hint = '') use ($hasIssue) {
        $invalid = $hasIssue($action, $field);
        $description = trim($hint.($invalid ? ' incident-error-'.$action.'-'.$field : ''));
        return new \Illuminate\View\ComponentAttributeBag(array_filter([
            'aria-describedby' => $description, 'aria-invalid' => $invalid ? 'true' : null, 'autofocus' => $invalid,
        ]));
    };
    $incidentError = static fn ($action, $field) => $hasIssue($action, $field) ? view('correlateops::rule-error', [
        'errorPrefix' => 'incident-error-'.$action.'-', 'field' => $field, 'issues' => [$field => $incidentDraft['message']],
    ]) : '';
    $eventDetail = isset($queryFilters['event']);
    $title = match (true) {
        $eventDetail => 'Event details',
        $incidentId !== null => $incident->title ?? 'Incident unavailable',
        $alertId !== null => $alert->rule_name ?? 'Alert unavailable',
        $signalId !== null => $rows[0]['class'] ?? 'Signal evidence',
        $fingerprint !== null => $rows[0]['class'] ?? 'Exception history',
        default => $sectionTitle,
    };
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} · CorrelateOps</title>
    <link rel="stylesheet" href="{{ $link('asset', ['asset' => 'dashboard.css']) }}">
    <script src="{{ $link('asset', ['asset' => 'dashboard.js']) }}" defer></script>
</head>
<body data-now="{{ time() }}">
<div role="status" id="submit-status" aria-live="polite"></div>
@include('correlateops::icons')
<a class="skip" href="#content">Skip to content</a>
<aside id="sidebar">
    <a class="brand" @isset($sections['overview']) href="{{ $link('overview') }}" aria-label="CorrelateOps overview" @endisset>
        @include('correlateops::logo')
        <span>CorrelateOps</span>
    </a>
    <nav aria-label="Dashboard">
        @foreach($sections as $name => $label)
            <a href="{{ $link($name, in_array($name, ['alerts', 'alert-rules', 'incidents', 'settings']) ? [] : ['hours' => $hours]) }}" aria-label="{{ $label }}" title="{{ $label }}" @if($name === $section) aria-current="page" @endif>
                <svg aria-hidden="true"><use href="#{{ $name }}"/></svg><span>{{ $label }}</span>
            </a>
        @endforeach
    </nav>
    <div class="local"><svg aria-hidden="true"><use href="#database"/></svg><span>Local storage</span></div>
</aside>
<div class="workspace">
    <header>
        <button id="toggle" aria-controls="sidebar" aria-label="Toggle navigation" aria-expanded="true" hidden><svg aria-hidden="true"><use href="#panel"/></svg></button>
        <div class="service"><svg aria-hidden="true"><use href="#service"/></svg><strong>{{ $service }}</strong></div>
        <span class="environment">{{ $environment }}</span>
        @if($release !== null)<span class="release"><svg aria-hidden="true"><use href="#tag"/></svg>{{ $release }}</span>@endif
        <button id="theme" hidden aria-label="Switch theme"><svg aria-hidden="true"><use href="#moon"/></svg></button>
        <form method="post" action="{{ $link('logout') }}">
            @csrf
            <button class="logout" type="submit" title="Sign out of CorrelateOps" aria-label="Sign out of CorrelateOps">
                <svg aria-hidden="true"><use href="#logout"/></svg><span>Sign out</span>
            </button>
        </form>
    </header>
    <main id="content">
        @if($eventDetail && isset($sections[$back['screen'] ?? '']))
            <a class="back" href="{{ $link($back['screen'], array_diff_key($back, ['screen' => true, 'anchor' => true])) }}">← {{ match ($back['screen']) {
                'exceptions' => 'Exception history',
                'signals' => 'Signal evidence',
                'alerts' => 'Alert evidence',
                'incidents' => ($back['view'] ?? null) === 'evidence' ? 'Incident evidence' : 'Incident details',
                default => $sections[$back['screen']],
            } }}</a>
        @elseif($eventDetail)
            <a class="back" href="{{ $link('events', array_intersect_key($range, ['kind' => true, 'hours' => true]) + ['page' => $page]) }}">← Events</a>
        @elseif($group)
            @php($backLabel = $incidentId && $status === 'follow-ups' ? 'Follow-ups' : $sections[$section])
            <a class="back" href="{{ $link($section, $range + ($returnPage > 1 ? ['page' => $returnPage] : [])) }}">← {{ $fingerprint ? 'Exception groups' : $backLabel }}</a>
        @endif
        <div class="heading">
            <h1>{{ $title }}</h1>
            <div class="controls">
                @if(!$eventDetail && !in_array($section, ['health', 'alerts', 'alert-rules', 'incidents', 'settings']) && $signalId === null)
                    <details>
                        <summary><svg aria-hidden="true"><use href="#clock"/></svg>{{ $ranges[$hours] }}<svg aria-hidden="true"><use href="#down"/></svg></summary>
                        <div class="options">
                            @foreach($ranges as $value => $label)
                                <a href="{{ $link($section, $group + ['hours' => $value] + ($queryFilters ?? [])) }}" @if($value === $hours) aria-current="true" @endif>{{ $label }}</a>
                            @endforeach
                        </div>
                    </details>
                @endif
                <a class="button" aria-label="Refresh" title="Refresh" href="{{ $link($section, $group + $range + ['page' => $page ?? 1]) }}{{ isset($reportSelection) ? '#new-rule' : '' }}"><svg aria-hidden="true"><use href="#refresh"/></svg></a>
            </div>
        </div>
        @isset($diagnosis)
            @include('correlateops::diagnosis')
        @endisset
        @if($error)
            <section class="panel empty" role="alert">
                <h2>{{ $error }}</h2>
                @if($section === 'settings')
                    <p>Check local configuration and private storage permissions before retrying.</p>
                @else
                    <p>Check the local connection and migration, then run <code>php artisan correlateops:test</code>.</p>
                @endif
            </section>
        @elseif($eventDetail)
            @include('correlateops::event-detail')
        @elseif($section === 'settings')
            @include('correlateops::settings')
        @elseif($section === 'health')
            @include('correlateops::health')
        @elseif(isset($collector))
            @include('correlateops::collector')
        @elseif($section === 'slow-queries')
            @include('correlateops::slow-queries')
        @elseif($section === 'signals')
            @include('correlateops::signals')
        @elseif($section === 'incidents')
            @include('correlateops::incidents')
        @elseif($section === 'alerts' || $section === 'alert-rules')
            @include('correlateops::alerts')
        @else
            @unless($enabled)<p class="notice">Capture is off. Only previously stored events are shown.</p>@endunless
            @if($section === 'overview')
                @include('correlateops::overview', $overview)
            @endif
            @if($section === 'events')
                <div class="event-tools">
                <form class="rule-form event-filters" method="get" action="{{ $link('events') }}">
                    <input type="hidden" name="hours" value="{{ $hours }}">
                    <label>Event type
                        <select name="kind">
                            <option value="">All events</option>
                            @foreach(\CorrelateOps\LaravelPhp\Dashboard\DashboardData::KINDS as $key => $type)
                                <option value="{{ $key }}" @selected(($queryFilters['kind'] ?? null) === $key)>{{ $type }}</option>
                            @endforeach
                        </select>
                    </label>
                    <button class="action" type="submit">Apply filter</button>
                </form>
                <form class="rule-form event-filters" method="get" action="{{ $link('events') }}">
                    @foreach($range + ['page' => $page] as $name => $value)
                        <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                    @endforeach
                    <label>Exact Event ID
                        <input name="event" pattern="[a-f0-9]{32}" required autocomplete="off" spellcheck="false"
                               placeholder="32 lowercase hex characters" aria-describedby="lookup-hint" @if($invalidLookup) aria-invalid="true" autofocus @endif>
                    </label>
                    <button class="action" type="submit">Find event</button>
                </form>
                </div>
                <p id="lookup-hint" @if($invalidLookup) class="notice" role="alert" @endif>
                    @if($invalidLookup) Enter 32 lowercase hexadecimal characters. @endif
                    Find event searches all retained types and dates in this service and environment.
                </p>
            @endif
            @if($limited)
                @php($sampleUnit = $group ? 'occurrences in this group' : ($section === 'exceptions' ? 'exceptions' : 'events'))
                <p class="notice">Showing the latest 1,000 {{ $sampleUnit }} in this period.
                    {{ $section === 'overview' ? 'The charts and recent exceptions below cover this sample only.' : 'Counts and times cover this sample only.' }}
                </p>
            @endif
            @if($group)
                @include('correlateops::history')
            @else
                @if($section === 'overview')
                    @include('correlateops::activity')
                @endif
                @include('correlateops::records')
            @endif
        @endif
    </main>
</div>
</body>
</html>
