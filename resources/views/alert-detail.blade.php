@php($reasons = \CorrelateOps\LaravelPhp\Alerts\AlertManager::RESOLUTIONS)
<section class="response panel">
    <div>
        <h2>{{ ucfirst($alert->status) }} · {{ $rows[0]['class'] ?? \CorrelateOps\LaravelPhp\Alerts\MonitorRule::LABELS[$monitor] ?? 'Repeated exception' }}</h2>
        <p>Opened @include('correlateops::relative-time', ['instant' => $alert->opened_at])</p>
        @if($alert->acknowledged_at)<p>Acknowledged @include('correlateops::relative-time', ['instant' => $alert->acknowledged_at])</p>@endif
        @if($alert->resolved_at)<p>Resolved @include('correlateops::relative-time', ['instant' => $alert->resolved_at]) · {{ $reasons[$alert->resolution] }}</p>@endif
        @if($monitor && !$deliveries)
            <p>{{ $channelsInstalled ? 'Dashboard only. No notification was queued when this alert opened.' : 'Delivery history unavailable. Check the monitor migrations.' }}</p>
        @endif
        @foreach($deliveries as $notification)
            <p>
                <strong>{{ \CorrelateOps\LaravelPhp\Alerts\MonitorRule::CHANNELS[$notification->channel ?? 'webhook'] ?? 'Other' }}</strong> ·
                @if($notification->state === 'sent')
                    {{ ($notification->channel ?? null) === 'email' ? 'Accepted by the mailer. Inbox delivery is unconfirmed.' : 'Notification accepted' }}
                @elseif($notification->state === 'failed')
                    Notification failed · {{ match ($notification->outcome) {
                        'InvalidConfiguration' => $notification->reason === 'unconfigured' ? 'Channel unavailable at opening' : 'Sender configuration',
                        'DestinationChanged' => 'Destination changed',
                        'Expired' => 'Notification expired',
                        'AccessDenied' => 'Access denied',
                        'Rejected' => 'Receiver rejected the request',
                        'TransportFailure' => 'Check the connection and TLS settings',
                        default => 'Retry limit reached',
                    } }}
                @elseif($notification->state === 'cancelled')
                    Notification cancelled after response
                @elseif($notification->reason === 'sending')
                    Sending notification
                @elseif($notification->reason === 'responded')
                    Notification awaiting cancellation
                @elseif($notification->reason === 'expired')
                    Notification expired. No further attempts.
                @elseif($notification->reason === 'changed')
                    Destination changed. Restore the original destination before the next attempt to avoid a permanent failure.
                @elseif($notification->reason === 'paused')
                    Delivery paused. Restore the original destination before expiry
                    @include('correlateops::relative-time', ['instant' => (int) $notification->expires_at])
                @elseif($notification->attempts)
                    Notification retry due @include('correlateops::relative-time', ['instant' => (int) $notification->available_at])
                @else
                    Notification pending since @include('correlateops::relative-time', ['instant' => (int) $notification->available_at])
                @endif
                @if($notification->attempts) · {{ $notification->attempts }} {{ $notification->attempts === 1 ? 'attempt' : 'attempts' }}@endif
            </p>
            @if($notification->reason === 'unconfigured')
                <div class="delivery-help">
                    <p>CorrelateOps could not verify a destination when the alert opened. It sent no message and will not retry this opening.</p>
                    <p>Run <code>php artisan correlateops:notify --status</code> to check settings without sending. After repair, refresh cached configuration and restart long-running processes. New alerts use the updated settings.</p>
                </div>
            @elseif($notification->reason === 'sender_config')
                <p class="delivery-help">Check the PHP cURL extension in the process running <code>correlateops:notify</code>. This delivery is final.</p>
            @elseif($notification->state === 'failed' && $notification->outcome === 'DestinationChanged')
                <div class="delivery-help">
                    <p>The sender found a different destination after this notification was queued. CorrelateOps blocked delivery to that destination and will not retry this message.</p>
                    <p>Check that detection and delivery use the same
                        @switch($notification->channel ?? 'webhook')
                            @case('email') <code>CORRELATEOPS_ALERT_EMAIL</code>. @break
                            @case('webhook') <code>CORRELATEOPS_ALERT_WEBHOOK_URL</code>. @break
                            @default destination.
                        @endswitch
                        Refresh cached configuration and restart any running <code>schedule:work</code> process.</p>
                </div>
            @endif
        @endforeach
        @if($sourceRule && isset($sections['alert-rules']))
            <p><a href="{{ $link('alert-rules', ['rule' => $sourceRule]) }}#rule-{{ $sourceRule }}">View current rule and evaluation</a></p>
        @endif
        @if($deliveries && isset($sections['health']))
            <p><a href="{{ $link('health') }}#notifications">Check notification health</a></p>
        @endif
        @if($monitor)
            <p>{{ \CorrelateOps\LaravelPhp\Alerts\MonitorRule::LABELS[$monitor] }} · {{ $alert->signal_count }} matching {{ $alert->signal_count == 1 ? 'event' : 'events' }}</p>
        @else
        <a href="{{ $link('signals', ['signalId' => $signal->group_key]) }}">View current Signal</a>
        @endif
    </div>
    @if($alert->active && !$canRespond)
        <p class="notice">Alert actions are unavailable. Rebuild the route cache and run <code>php artisan correlateops:doctor</code>.</p>
    @elseif($alert->active)
        <div class="response-actions">
            @if($alert->status === 'open')
                <form method="post" action="{{ $link('respond', ['action' => 'acknowledge'] + $group + $range) }}">
                    @csrf
                    <input type="hidden" name="version" value="{{ $alert->version }}">
                    <button class="action primary">Acknowledge</button>
                </form>
            @endif
            <form method="post" action="{{ $link('respond', ['action' => 'resolve'] + $group + $range) }}">
                @csrf
                <input type="hidden" name="version" value="{{ $alert->version }}">
                <select name="reason" aria-label="Resolution reason" required>
                    <option value="">Resolution reason</option>
                    @foreach($reasons as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                </select>
                <button class="action">Resolve</button>
            </form>
        </div>
    @endif
</section>
@if($incidentsInstalled && app('router')->has('correlateops.dashboard.incidents'))
    @if($linkedIncident)
        <p><a href="{{ $link('incidents', ['incidentId' => $linkedIncident->public_id]) }}">View incident · {{ ucfirst($linkedIncident->status) }}</a></p>
    @elseif($alert->active)
        <details class="match-log declaration" @if($incidentDraft) open @endif>
            <summary>Declare incident <svg aria-hidden="true"><use href="#down"/></svg></summary>
            <form class="rule-form panel" method="post" autocomplete="off" @if($incidentDraft) data-draft @endif action="{{ $link('declare', $group + $range) }}">
                @csrf
                @if($incidentDraft && empty($incidentDraft['field']))<p class="notice" role="alert" tabindex="-1" autofocus>{{ $incidentDraft['message'] }}</p>@endif
                <input type="hidden" name="version" value="{{ $incidentDraft['version'] ?? $alert->version }}">
                <label>Incident title<input name="title" {{ $incidentValidation('declare', 'title') }} maxlength="120" value="{{ $incidentDraft['fields']['title'] ?? '' }}" required></label>
                {{ $incidentError('declare', 'title') }}
                <label>Impact summary<textarea name="summary" {{ $incidentValidation('declare', 'summary') }} rows="3" maxlength="500" required>{{ $incidentDraft['fields']['summary'] ?? '' }}</textarea></label>
                {{ $incidentError('declare', 'summary') }}
                <label>Incident severity
                    <select name="severity" {{ $incidentValidation('declare', 'severity') }} required>
                        <option value="">Select severity</option>
                        @foreach(\CorrelateOps\LaravelPhp\Incidents\IncidentManager::SEVERITIES as $level)
                            <option value="{{ $level }}" @selected(($incidentDraft['fields']['severity'] ?? null) === $level)>{{ ucfirst($level) }}</option>
                        @endforeach
                    </select>
                </label>
                {{ $incidentError('declare', 'severity') }}
                <small>Keep secrets and personal data out of this report. The Alert stays unchanged.</small>
                <button class="action primary">Declare incident</button>
            </form>
        </details>
    @endif
@endif
<details class="match-log">
    <summary>Recent rule matches <svg aria-hidden="true"><use href="#down"/></svg></summary>
    @foreach($matches as $match)
        <p>@include('correlateops::recorded-time', ['instant' => $match->recorded_at]) · {{ $match->rule_name }} v{{ $match->rule_version }} ·
            @if($monitor)
                {{ $match->signal_count }} matching {{ $match->signal_count == 1 ? 'event' : 'events' }} · {{ ucfirst($match->severity) }} Alert</p>
            @else
            {{ ucfirst($match->signal_severity) }} Signal with {{ $match->signal_count }} events met the {{ ucfirst($match->minimum) }} threshold · {{ ucfirst($match->severity) }} Alert</p>
            @endif
    @endforeach
</details>
@include('correlateops::history')
