@php
    $unknown = $settingsUnavailable || ($diagnosis->checks['settings']['status'] ?? null) === 'unavailable';
    $paused = ($diagnosis->checks['capture']['status'] ?? null) === 'unavailable';
@endphp
<div class="panels health">
    <section class="panel">
        <h2>Local capture</h2>
        <dl>
            <div><dt>Reporting</dt><dd>{{ $paused ? 'Paused' : ($enabled ? 'Enabled' : 'Disabled') }}</dd></div>
            <div><dt>Event storage</dt><dd>{{ $unknown ? 'Unavailable' : ($capture->get('correlateops.event_processing') === 'queue' ? 'Queued' : 'Synchronous') }}</dd></div>
            <div><dt>Event table</dt><dd>Readable</dd></div>
            <div><dt>Retention setting</dt><dd>{{ $retention ? $retention.($retention === 1 ? ' day' : ' days') : 'Unavailable' }}</dd></div>
            @if($expiry)
                <div><dt>Eligible for next prune</dt><dd>
                    @if($expiry['limited'] && !$expiry['eligible'])
                        Scan incomplete
                    @else
                        {{ $expiry['limited'] ? 'At least ' : '' }}{{ number_format($expiry['eligible']) }}
                    @endif
                </dd></div>
                <div><dt>Protected past retention</dt><dd>
                    @if($expiry['limited'] && !$expiry['protected'])
                        Count incomplete
                    @else
                        {{ $expiry['limited'] ? 'At least ' : '' }}{{ number_format($expiry['protected']) }}
                    @endif
                </dd></div>
            @endif
            @foreach(['Oldest event' => $oldest, 'Latest event' => $latest] as $caption => $instant)
                <div><dt>{{ $caption }}</dt><dd>
                    @if($instant)
                        @include('correlateops::relative-time', ['instant' => $instant])
                    @else
                        {{ $invalidDate ? 'Invalid date' : 'None' }}
                    @endif
                </dd></div>
            @endforeach
        </dl>
        @if(!$retention && !$unknown)
            <p class="notice">Check the monitoring database and set retention to 1–3,650 days in Settings.</p>
        @elseif($expiry)
            @if($expiry['limited'])
                <p class="notice">Only part of the history was checked.
                    {{ ($expiry['needs_upgrade'] ?? false) ? 'Upgrade local storage to save progress between runs.' : 'Pruning continues the search across runs.' }}
                    Previewing does not move the scan position.</p>
            @endif
            @if($expiry['protected'])
                <p>Rule windows, active alerts and incidents can keep older evidence. Events shared by rules can protect other members of the same group.</p>
            @endif
            @if($pruningStreak >= 2 && $expiry['eligible'])
                <p class="notice" role="status">The last {{ number_format($pruningStreak) }} scheduled runs each removed 5,000 events.
                    Preview with <code>php artisan correlateops:prune --dry-run</code>. Run <code>php artisan correlateops:prune</code> in separate batches until caught up.</p>
            @elseif($expiry['eligible'])
                <p>The next run can remove up to 5,000 eligible events. Preview with <code>php artisan correlateops:prune --dry-run</code>.</p>
            @endif
        @endif
        <p>Read access does not confirm successful writes.</p>
        @unless($eventQueue)
            <p><a href="{{ $link('health', ['queue' => 1]) }}#event-queue">Inspect event queue →</a></p>
        @endunless
        @include('correlateops::schedule-status', ['compact' => false])
    </section>
    <section class="panel">
        <div class="panel-title">
            <h2>Collector settings</h2>
            @if(!$unknown && isset($sections['settings']))<a href="{{ $link('settings') }}">Edit settings</a>@endif
        </div>
        @if($unknown)
            <p>Collector choices are unavailable. Check the monitoring database and restart long-running processes after recovery.</p>
        @else
            @unless($enabled && !$paused)<p>Reporting is paused. The configured collectors below are inactive.</p>@endunless
            <dl>
                @foreach($settings as $name => $setting)
                    <div><dt>{{ $name }}</dt><dd>{{ $setting }}</dd></div>
                @endforeach
            </dl>
            <p>Run <code>php artisan correlateops:test</code> to check settings. Restart long-running processes after changes. Rebuild cached configuration if you edited Laravel defaults.</p>
        @endif
    </section>
</div>
@if($eventQueue)
    <section class="panel health" id="event-queue" tabindex="-1">
        <div class="panel-title">
            <h2>Event queue</h2>
            @isset($sections['settings'])<a href="{{ $link('settings') }}#event_processing">Edit event storage</a>@endisset
        </div>
        <dl>
            <div><dt>This process</dt><dd>{{ \CorrelateOps\LaravelPhp\Installation\QueueChecks::MODES[$eventQueue['producer']] }}</dd></div>
            <div><dt>Pending jobs</dt><dd>{{ $eventQueue['pending'] === null ? 'Unavailable' : number_format($eventQueue['pending']) }}</dd></div>
            <div><dt>Worker activity</dt><dd>
                {{ ['recent' => 'Recent', 'stale' => 'Stale', 'unknown' => 'No heartbeat yet', 'unavailable' => 'Unavailable'][$eventQueue['worker']] }}
                @if($eventQueue['last']) · @include('correlateops::relative-time', ['instant' => $eventQueue['last']]) @endif
            </dd></div>
            <div><dt>Last recorded worker storage</dt><dd>
                @if($eventQueue['stored'])
                    @include('correlateops::relative-time', ['instant' => $eventQueue['stored']])
                @else
                    {{ $eventQueue['worker'] === 'unavailable' ? 'Unavailable' : 'No success recorded' }}
                @endif
            </dd></div>
            @foreach(['retries' => 'Retries scheduled', 'failed' => 'Failed jobs', 'rejected' => 'Enqueue failures'] as $key => $label)
                <div><dt>{{ $label }} today</dt><dd>{{ $eventQueue[$key] === null ? 'Unavailable' : number_format($eventQueue[$key]) }}</dd></div>
            @endforeach
        </dl>
        @if($eventQueue['error'])
            <p class="notice">{{ $eventQueue['error'] }}</p>
        @elseif($eventQueue['pending'] >= \CorrelateOps\LaravelPhp\LocalEventQueue::MAX_JOBS)
            <p class="notice">Queue capacity reached. New events are dropped until workers reduce the backlog.</p>
        @endif
        @if($eventQueue['producer'] !== 'queue' && $eventQueue['pending'] !== null)
            @if($eventQueue['pending'] === 0)
                <p>Empty at this check. Confirm all producers have switched and check again before stopping workers.</p>
            @elseif(!$eventQueue['workerEnabled'])
                <p class="notice">Capture is disabled. Pending jobs will fail if processed now. Restore the original configuration before draining.</p>
            @else
                <p class="notice">Pending work remains. Keep the dedicated worker running with the original keys, queue and storage until it drains.</p>
            @endif
        @endif
        @if($eventQueue['worker'] !== 'recent' && $eventQueue['workerEnabled'] && ($eventQueue['producer'] === 'queue' || $eventQueue['pending']))
            <p class="notice">Check the shared cache and the dedicated worker. Pending events need a worker to reach storage.</p>
            <code class="worker-command">php artisan queue:work <span>--queue=correlateops</span></code>
        @endif
        @if($eventQueue['failed'] || $eventQueue['rejected'])
            <p class="notice">Check queue and event storage access with <code>php artisan correlateops:test</code>. Inspect failed jobs in Laravel. Events that failed to enqueue cannot be retried.</p>
        @endif
        <p>Pending includes delayed and reserved jobs across the <code>correlateops</code> queue. A recent heartbeat means worker activity within three minutes. Storage times and daily counts use the shared cache.</p>
        @if($eventQueue['queueId'] && $eventQueue['destination'])
            <p>Queue <code>{{ $eventQueue['queueId'] }}</code> · Storage <code>{{ $eventQueue['destination'] }}</code></p>
            <p>Compare these references on producers and workers with <code>php artisan correlateops:doctor --queue</code>.</p>
        @endif
    </section>
@endif
@if(!$legacyOutbox && $webhook !== 'Disabled')
    <p class="notice">The notification outbox is missing. Repeated exception alerts with webhooks enabled cannot be saved. Install the <code>correlateops-notification-migrations</code> migration, then rerun <code>php artisan correlateops:signals</code>.</p>
@endif
@if($detection !== null || $notifications !== null)
    <div class="panels health">
        @if($detection !== null)
            <section class="panel" id="detection">
                <h2>Signal detection</h2>
                <div class="detection-status">@include('correlateops::detection-status')</div>
                @if($run = $detection['run'] ?? null)
                    <h3>Last detection run</h3>
                    <p>@include('correlateops::relative-time', ['instant' => $run['time']])
                        · {{ $run['processed'] }} exceptions processed · {{ $run['invalid'] }} skipped</p>
                    @if($run['webhook_failures'])
                        <p class="notice">Partial detection. Local alerts saved. {{ $run['webhook_failures'] }} {{ $run['webhook_failures'] === 1 ? 'opening webhook' : 'opening webhooks' }} failed for repeated exceptions.
                            @if($notifications !== null)
                                <a href="#notifications">Check notifications</a>
                            @endif
                        </p>
                    @endif
                    <dl>
                        <div><dt>Monitors checked</dt><dd>{{ $run['checked'] }}</dd></div>
                        <div><dt>Unavailable</dt><dd>{{ $run['unavailable'] }}</dd></div>
                        <div><dt>Needing another check</dt><dd>{{ $run['backlogged'] }}</dd></div>
                    </dl>
                    <p>Monitor activity · {{ number_format($run['fresh']) }} new event checks · {{ number_format($run['matched']) }} matches</p>
                    <p>Counts are per rule. Matches include late events and health alerts.</p>
                    <p>Monitor alerts · {{ $run['opened'] }} opened · {{ $run['updated'] }} updated · {{ $run['suppressed'] }} suppressed</p>
                    @if($run['deferred'])
                        <p>Other monitors await their turn. Each run checks up to 20 rules.</p>
                    @endif
                    @if(isset($sections['alert-rules']))
                        <p><a href="{{ $link('alert-rules') }}">Check current pending events and rule decisions →</a></p>
                    @endif
                @endif
                @if(isset($detection['invalid']))
                    <p class="notice repair-guide">
                        <strong>{{ $detection['reason'] }}</strong>
                        @if($detection['reference'])
                            <span>Event ID</span>
                            <code>{{ substr($detection['reference'], 0, 16) }}<wbr>{{ substr($detection['reference'], 16) }}</code>
                        @endif
                        <span>After repair, recheck up to 100 skipped exceptions with this command.</span>
                        <code>php artisan correlateops:signals <span>--retry-invalid</span></code>
                    </p>
                @endif
                <p>Each run processes up to {{ \CorrelateOps\LaravelPhp\Signals\SignalDetector::BATCH }} exceptions. If the backlog grows, check the Laravel scheduler or run <code>php artisan correlateops:signals</code> to process one batch.</p>
                <p>The last successful run is available for seven days when the command and dashboard share a persistent cache. Manual runs count too.</p>
            </section>
        @endif
        @if($notifications !== null)
            <section class="panel" id="notifications">
                <h2>Notifications</h2>
                <dl>
                    @if($channels = \CorrelateOps\LaravelPhp\Notifications\ChannelDestination::available(config()))
                        <div><dt>Configured channels</dt><dd>{{ implode(', ', array_map('ucfirst', $channels)) }}</dd></div>
                    @endif
                    <div><dt>Webhook</dt><dd>{{ $webhook }}</dd></div>
                    @foreach(['pending', 'processing', 'sent', 'failed', 'cancelled'] as $state)
                        <div><dt>{{ ucfirst($state) }}</dt><dd>{{ number_format($notifications[$state] ?? 0) }}</dd></div>
                    @endforeach
                </dl>
                @if($webhook === 'Invalid configuration' && $legacyOutbox)
                    <p class="notice">Local detection continues. Webhooks fail at opening and will not be retried.
                        Check <code>{{ implode(' and ', \CorrelateOps\LaravelPhp\Notifications\WebhookDestination::invalidVariables(config())) }}</code>.
                        Refresh cached configuration and restart long-running processes after repair.</p>
                @endif
                @if(in_array('email', $channels, true))
                    @foreach(\CorrelateOps\LaravelPhp\Notifications\ChannelDestination::emailWarnings(config()) as $warning)
                        <p class="notice">{{ $warning }}</p>
                    @endforeach
                @elseif(isset($channelTotals['email']))
                    <p class="notice">Email unavailable. Check <code>CORRELATEOPS_ALERT_EMAIL</code>.</p>
                @endif
                @foreach($channelTotals as $key => $totals)
                    <h3>{{ \CorrelateOps\LaravelPhp\Alerts\MonitorRule::CHANNELS[$key] ?? 'Other' }}</h3>
                    <p class="delivery-counts">
                        {{ $totals['pending'] ?? 0 }} pending · {{ $totals['processing'] ?? 0 }} processing ·
                        {{ $totals['sent'] ?? 0 }} accepted · {{ $totals['failed'] ?? 0 }} failed · {{ $totals['cancelled'] ?? 0 }} cancelled
                    </p>
                    @if($totals['due'])
                        <p class="notice">Oldest delivery due @include('correlateops::relative-time', ['instant' => $totals['due']])</p>
                    @endif
                    @if(isset($totals['paused']) || isset($totals['expired']) || isset($totals['changed']))
                        <p>Includes {{ implode(' · ', array_filter([
                            isset($totals['paused']) ? $totals['paused'].' paused' : null,
                            isset($totals['expired']) ? $totals['expired'].' expired' : null,
                            isset($totals['changed']) ? $totals['changed'].' with a changed destination' : null,
                        ])) }}</p>
                    @endif
                    @if(isset($totals['paused']))
                        <p class="notice">Delivery is paused. Only the original destination can receive pending messages before they expire.</p>
                    @endif
                    @if(isset($totals['unconfigured']))
                        <p class="notice">{{ $totals['unconfigured'] }} failed at opening. No message was sent. Updated settings apply to new alerts.</p>
                    @endif
                    @if(isset($totals['sender_config']))
                        <p class="notice">{{ $totals['sender_config'] }} failed during delivery. Check the PHP cURL extension on the sender.</p>
                    @endif
                @endforeach
                <p>Check counts without sending using <code>php artisan correlateops:notify --status</code>. Email acceptance confirms handoff to the mailer. Inbox delivery depends on the mail service.</p>
                @if($failedAlerts && isset($sections['alerts']))
                    <h3>Failed deliveries</h3>
                    @foreach($failedAlerts as $failedId)
                        <p><a href="{{ $link('alerts', ['alertId' => $failedId]) }}">Alert {{ $failedId }}</a></p>
                    @endforeach
                @endif
                <p>Counts cover all retained notifications.
                    @isset($sections['alerts'])
                        Open an <a href="{{ $link('alerts') }}">Alert</a> to check delivery attempts and outcomes.
                    @else
                        Refresh cached routes to open Alerts.
                    @endisset
                </p>
            </section>
        @endif
    </div>
@endif
