@php
    $path = $link('overview');
    $scope = [$path, $service, $environment, config('correlateops.connection'), auth('correlateops')->id()];
    $collectors = array_filter(\CorrelateOps\LaravelPhp\MonitoringSettings::COLLECTORS,
        static fn ($key) => $capture->get('correlateops.capture_'.$key) === true, ARRAY_FILTER_USE_KEY);
@endphp
<section id="setup" class="panel setup" aria-labelledby="setup-title" data-setup="{{ hash('sha256', json_encode($scope)) }}">
    <div class="panel-title">
        <h2 id="setup-title">Setup checklist</h2>
        <button type="button" class="button" data-dismiss-setup hidden>Dismiss</button>
    </div>
    <ol>
        <li>
            <h3>Dashboard access</h3>
            <p>Signed in at <code>{{ $path }}</code></p>
            <p>{{ $service }} · {{ $environment }}</p>
        </li>
        <li>
            <h3>Active collectors</h3>
            <p>{{ !$enabled ? 'Capture is paused.' : (implode(', ', $collectors) ?: 'No automatic collectors enabled.') }}</p>
            @isset($sections['settings'])
                <a href="{{ $link('settings') }}">Review settings</a>
            @endisset
        </li>
        <li>
            <h3>First event</h3>
            @if($firstEvent)
                <p>Local capture has data for this service and environment.</p>
                <a href="{{ $link('events', ['event' => $firstEvent]) }}">Open first retained event</a>
            @elseif(!$enabled)
                <p>Resume capture to record your first event.</p>
            @else
                <p>In development, run <code>php artisan correlateops:test <span>--event</span></code>. This can trigger alert rules.</p>
                @if($capture->get('correlateops.event_processing') === 'queue')
                    <p>Queued events appear after the worker stores them.</p>
                @endif
            @endif
        </li>
    </ol>
    <details class="first-alert" @if(request()->query('setup') === '1') open @endif>
        <summary>Verify your first alert <span>Optional</span><svg aria-hidden="true"><use href="#down"/></svg></summary>
        @if(!$firstAlertReady)
            <p>Alert monitoring needs additional tables. Review <code>php artisan correlateops:install --plan</code> and complete the local installation.</p>
            <a href="{{ $link('health') }}#setup-checks">Review installation checks</a>
        @elseif(!isset($sections['alert-rules'], $sections['alerts']) || !$canRespond)
            <p>Alert routes are unavailable. Rebuild the route cache and run <code>php artisan correlateops:doctor</code>.</p>
        @elseif(!$enabled || $settingsUnavailable)
            <p>Restore capture before testing an alert. <a href="{{ $link('health') }}#setup-checks">Review setup checks</a></p>
        @else
            <p>Use a disposable local app with no other rules or notification destinations. The test writes a real event. Other rules can match it, and the scheduler also runs the sender.</p>
            <ol>
                <li>
                    <h3>Enable the rule</h3>
                    @if($capture->get('correlateops.event_processing') === 'queue')
                        <p>Drain earlier test events before enabling. The rule can match events that reach storage later.</p>
                    @endif
                    <p>The example matches one <code>correlateops.test</code> event in five minutes. Leave all channels unchecked. Select <strong>Create rule</strong>, then <strong>Enable</strong>.</p>
                    <a href="{{ $link('alert-rules', ['example' => 'first-alert']) }}#new-rule">Open example rule</a>
                </li>
                <li>
                    <h3>Record a fresh event</h3>
                    <p>Run <code>php artisan correlateops:test <span>--event</span></code> after enabling. Keep the printed Event ID. Previously stored events only help with preview.</p>
                    @if($capture->get('correlateops.event_processing') === 'queue')
                        <p>Wait for storage. If the event stays queued, <a href="{{ $link('health', ['queue' => 1]) }}#event-queue">check the worker</a>.</p>
                    @endif
                    <p>If dropped, check custom event sampling and rate limits.</p>
                </li>
                <li>
                    <h3>Match the evidence</h3>
                    <p>After storage, run <code>php artisan correlateops:signals</code>{{ config('correlateops.schedule_signals') === true ? ' or wait for scheduled detection' : '' }}.</p>
                    <p>Open the printed event link. Under <strong>Related evidence</strong>, open the alert for this rule and compare the Event ID. Resolve the alert, then disable or delete the rule.</p>
                </li>
            </ol>
        @endif
    </details>
    <div class="setup-foot">
        <p>Retention defaults to seven days. Events expire only when pruning runs.</p>
        <a href="{{ $link('health') }}">Check capture health</a>
    </div>
</section>
