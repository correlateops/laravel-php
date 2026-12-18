@php
    $labels = [
        'off' => 'Off', 'unknown' => 'No run recorded', 'unavailable' => 'Cache unavailable',
        'ok' => 'Completed', 'stale' => 'Overdue', 'failed' => 'Failed',
    ];
    $problems = array_diff([$schedule['signals']['status'], $schedule['notify']['status']], ['ok', 'off']);
@endphp
@if($compact)
    <div class="rule-schedule">
        @if($schedule['signals']['status'] === 'off')
            Package scheduling is off.
        @else
            Detection · {{ $labels[$schedule['signals']['status']] }}
            <span>Delivery · {{ $labels[$schedule['notify']['status']] }}</span>
        @endif
        @isset($sections['health'])<a href="{{ $link('health') }}#schedule">Check scheduler</a>@endisset
    </div>
@else
    <h3 id="schedule">Package schedule</h3>
    <dl>
        <div><dt>Hourly pruning</dt><dd>
            {{ $unknown ? 'Paused' : $labels[$schedule['prune']['status']] }}
            @if($schedule['prune']['last'])
                · @include('correlateops::relative-time', ['instant' => $schedule['prune']['last']])
            @endif
        </dd></div>
    </dl>
    @if($unknown)
        <p>Restore access to the settings before pruning events.</p>
    @elseif($schedule['prune']['status'] === 'off')
        <p>Enable hourly pruning @if(isset($sections['settings']))in <a href="{{ $link('settings') }}#schedule_pruning">Settings</a>@endif or schedule <code>correlateops:prune</code> in Laravel.</p>
    @elseif($schedule['prune']['status'] !== 'ok')
        <p class="notice">Check the Laravel scheduler and logs. A host pruning schedule takes precedence. Only package runs appear here. Runs are overdue after 65 minutes.</p>
    @endif
    @if($schedule['signals']['status'] === 'off')
        <p>After installing Signals, set <code>CORRELATEOPS_SCHEDULE_SIGNALS=true</code> to run detection and delivery every minute.</p>
    @else
        <dl>
            @foreach(['signals' => 'Detection', 'notify' => 'Delivery'] as $task => $label)
                <div><dt>{{ $label }}</dt><dd>
                    {{ $labels[$schedule[$task]['status']] }}
                    @if($schedule[$task]['last'])
                        · @include('correlateops::relative-time', ['instant' => $schedule[$task]['last']])
                    @endif
                </dd></div>
            @endforeach
        </dl>
        @if($problems)
            <p class="notice">Check <code>php artisan schedule:list</code> and the scheduler logs. For local development, start <code>php artisan schedule:work</code> if no scheduler is running. This can send real notifications.</p>
        @endif
        <p>Every minute, Laravel checks rules and then sends due notifications. Runs are overdue after three minutes. This view uses the shared cache and excludes manual commands and custom host schedules.</p>
    @endif
@endif
