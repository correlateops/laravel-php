@php
    $result = $item->evaluation;
    $limit = \CorrelateOps\LaravelPhp\Alerts\MonitorEvaluator::BATCH;
@endphp
<div class="rule-status">
    @if($item->pending)
        <p><strong>{{ $item->pending > $limit ? $limit.'+' : $item->pending }} {{ $item->pending === 1 ? 'event' : 'events' }} waiting for evaluation</strong> · Before filters</p>
        @if($item->oldestPending)
            <p>{{ $item->pending > $limit ? 'Oldest in the first '.($limit + 1) : 'Oldest waiting event' }}
                @include('correlateops::relative-time', ['instant' => $item->oldestPending])</p>
        @endif
    @endif
    @if($result && array_key_exists('issue', $result))
        <p>{{ match ($result['issue']) {
            false => match (true) {
                isset($result['retention']) => 'Retention scan incomplete · The next check will continue searching',
                $definition->monitor === 'missing' => 'Check incomplete · Heartbeat status unknown',
                default => 'Check incomplete',
            },
            null => 'No issue detected',
            default => \CorrelateOps\LaravelPhp\Alerts\MonitorHealth::ISSUES[$result['issue']] ?? 'Issue detected',
        } }}</p>
    @elseif($result)
        <p><strong>Last batch</strong> @include('correlateops::relative-time', ['instant' => $result['time']])</p>
        @if(isset($result['fresh']))
            <p>{{ $result['fresh'] }} new {{ $result['fresh'] === 1 ? 'event' : 'events' }}
                @if($result['rechecked']) · {{ $result['rechecked'] }} rechecked @endif
                · {{ $result['matched'] }} matched
                @if($result['windows']) across {{ $result['windows'] }} {{ $result['windows'] === 1 ? 'window' : 'windows' }} @endif
            </p>
        @else
            <p>{{ $result['matched'] }} matched · Earlier batch totals unavailable</p>
        @endif
        @if(!$result['matched'])
            <p>No events matched the filters.</p>
        @else
            <p>Busiest window · {{ $result['peak'] }} {{ $result['peak'] === 1 ? 'event' : 'events' }} · {{ $definition->threshold }} required</p>
            @if($result['peak'] > $result['matched'])
                <p>The window includes matches from earlier batches.</p>
            @endif
            @if(isset($result['peakStart']))
                <p>{{ $clock->window($result['peakStart'], $definition->minutes * 60, true) }}</p>
            @endif
            @if($result['peak'] < $definition->threshold)
                <p>No alert opened. Each window must reach the threshold on its own.</p>
            @else
                <p>
                    @if($result['opened']) {{ $result['opened'] }} {{ $result['opened'] === 1 ? 'alert' : 'alerts' }} opened. @endif
                    @if($result['updated']) {{ $result['updated'] }} existing {{ $result['updated'] === 1 ? 'alert' : 'alerts' }} updated. @endif
                    @if($result['suppressed']) {{ $result['suppressed'] }} suppressed by cooldown. @endif
                </p>
                @if($result['updated'] && !$result['opened'])
                    <p>Only new openings trigger notifications.</p>
                @elseif($result['opened'])
                    <p>{{ $definition->channels ? 'Open alert history to check each delivery.' : 'Dashboard only. No notification channels were selected.' }}</p>
                @endif
            @endif
        @endif
    @elseif($item->checked_at && !$item->pending)
        <p>No recent batch to show</p>
    @endif
    @if($item->cooldown_until > now()->timestamp)
        <p>Cooldown ends @include('correlateops::relative-time', ['instant' => (int) $item->cooldown_until])</p>
    @endif
    @foreach(array_intersect($definition->channels, array_keys($channelHints)) as $channel)
        <p>{{ \CorrelateOps\LaravelPhp\Alerts\MonitorRule::CHANNELS[$channel] }} needs configuration. See Edit rule.</p>
    @endforeach
    @if($mailWarnings && in_array('email', $definition->channels, true))
        <p>Check the host mailer. @isset($sections['health'])<a href="{{ $link('health') }}#notifications">View email warnings</a>@else See Edit rule.@endisset</p>
    @endif
</div>
