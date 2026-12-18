@php
    $medium = \CorrelateOps\LaravelPhp\Signals\RepeatedExceptions::MEDIUM;
    $high = \CorrelateOps\LaravelPhp\Signals\RepeatedExceptions::HIGH;
    $window = \CorrelateOps\LaravelPhp\Signals\RepeatedExceptions::WINDOW;
@endphp
@if(!$installed)
    <section class="panel empty">
        <h2>Set up local Signals</h2>
        <p>Install the <code>correlateops-signal-migrations</code> migration. Enable <code>CORRELATEOPS_SCHEDULE_SIGNALS=true</code> with Laravel’s scheduler or run <code>php artisan correlateops:signals</code>.</p>
    </section>
@elseif($signalId !== null)
    @if(isset($signal))
        <p class="signal-rule">
            @if($start !== null)
                {{ number_format($total) }} matching exceptions in the {{ $clock->window($start, $window) }} window ({{ $clock->timezone }}).
            @else
                {{ number_format($total) }} matching exceptions. Window unavailable.
            @endif
            {{ ucfirst($signal->severity) }} severity starts at {{ $signal->severity === 'high' ? $high : $medium }} occurrences.
            @isset($sections['exceptions'])
                <a href="{{ $link('exceptions', $range + ['fingerprint' => $signal->fingerprint]) }}">View exception history</a>
            @endisset
        </p>
        @include('correlateops::history')
    @else
        <section class="panel empty"><h2>Signal unavailable</h2><p>Return to <a href="{{ $link('signals', $range) }}">Signals</a> to review retained evidence.</p></section>
    @endif
@else
    <p class="signal-rule">Matching exceptions in each {{ intdiv($window, 60) }}-minute window reach <strong>Medium</strong> at {{ $medium }} occurrences and <strong>High</strong> at {{ $high }}.</p>
    <section class="panel records">
        <div class="panel-title"><h2>Repeated exceptions</h2><span>Latest first · {{ $clock->timezone }}</span></div>
        @if(!$rows)
            <div class="empty">
                <svg aria-hidden="true"><use href="#signals"/></svg>
                <h3>No Signals recorded in this period</h3>
                <p>Try a longer time range or check the detection schedule in <a href="{{ $link('health') }}">Capture health</a>.</p>
            </div>
        @else
            <div class="scroll" tabindex="0" role="region" aria-label="Repeated exceptions">
                <table class="signals">
                    <thead><tr><th>Exception</th><th>Severity</th><th>Occurrences</th><th>Window</th><th>Last seen</th></tr></thead>
                    <tbody>
                        @foreach($rows as $row)
                            <tr>
                                <th scope="row">
                                    <a class="exception" href="{{ $link('signals', $range + ['signalId' => $row['signal']] + ($page > 1 ? ['from' => $page] : [])) }}">
                                        <span>{{ $row['class'] ?? 'Unknown exception' }}
                                            @if($row['route'])<small>{{ $row['route'] }}</small>@endif
                                        </span>
                                    </a>
                                </th>
                                <td><span class="severity {{ $row['severity'] }}">{{ ucfirst($row['severity']) }}</span></td>
                                <td>{{ number_format($row['occurrences']) }}<span class="mobile-label"> occurrences</span></td>
                                <td>{{ $row['start'] !== null ? $clock->window($row['start'], $window) : 'Time unavailable' }}</td>
                                <td><span class="mobile-label">Last seen </span>@include('correlateops::relative-time', ['instant' => $row['last']])</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @include('correlateops::pagination')
        @endif
    </section>
@endif
