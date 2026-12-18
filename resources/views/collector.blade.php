@php
    $jobs = $section === 'jobs';
    $incoming = $section === 'slow-requests';
    $timed = $collector->timed();
    $heading = $jobs ? 'Jobs by class' : ($incoming ? 'Routes by method' : 'Responses by method');
    $column = $jobs ? 'Job class' : ($incoming ? 'Method and route' : 'Method and result');
    $method = $queryFilters['method'] ?? null;
    $slowest = isset($queryFilters['sort']);
    $byMethod = array_diff_key($range, ['method' => true, 'group' => true, 'from' => true]);
    $byOrder = array_diff_key($range, ['sort' => true]);
    $milliseconds = static fn ($value) => rtrim(rtrim(number_format($value, 2), '0'), '.').' ms';
@endphp
@if(!$incoming)
    <nav class="status-tabs" aria-label="{{ $sections[$section] }} reports">
        <a href="{{ $link($section, ['hours' => $hours]) }}" @if(!$timed) aria-current="true" @endif>{{ $jobs ? 'Failed jobs' : 'Failures' }}</a>
        <a href="{{ $link($section, ['hours' => $hours, 'view' => 'slow']) }}" @if($timed) aria-current="true" @endif>{{ $jobs ? 'Slow attempts' : 'Slow responses' }}</a>
    </nav>
    @if($jobs)
        <p class="signal-rule">Slow attempts include retries and releases. A terminal failure can appear in both reports. Queue wait time is excluded.</p>
    @else
        <p class="signal-rule">Each retry counts separately. A slow failure can appear in both reports. Destinations are never recorded.</p>
    @endif
@endif
@if($detail)
    <a class="back" href="{{ $link($section, array_diff_key($range, ['group' => true, 'from' => true]) + ($returnPage > 1 ? ['page' => $returnPage] : [])) }}">← {{ $incoming ? 'All route groups' : 'All groups' }}</a>
@endif
@if(!$enabled || $capture->get('correlateops.capture_'.$collector->setting()) !== true)
    <p class="notice">Capture is off for {{ $collector->title() }}. Retained events are still visible. @if($enabled && isset($sections['settings']))<a href="{{ $link('settings') }}#capture_{{ $collector->setting() }}">Edit capture settings</a>@else<a href="{{ $link('health') }}">Check capture settings</a>@endif</p>
@elseif($timed && $threshold === null)
    <p class="notice">Choose a positive minimum duration for {{ strtolower($collector->title()) }} in Settings.</p>
@elseif($timed)
    <p class="signal-rule">Current capture threshold <strong>{{ number_format($threshold) }} ms</strong> or longer. Durations cover captured {{ strtolower($collector->title()) }} only.</p>
@endif
@if($limited)
    <p class="notice">Showing the latest 1,000 records in this period. Filters and statistics use this sample.</p>
@endif
@if($skipped)
    <p class="notice">{{ number_format($skipped) }} {{ $skipped === 1 ? 'record was' : 'records were' }} excluded because of incomplete or invalid data.</p>
@endif
@if(!$detail && ($methods || $method))
    <nav class="status-tabs method-tabs" aria-label="Filter by HTTP method">
        <a href="{{ $link($section, $byMethod) }}" @if(!$method) aria-current="true" @endif>All methods ({{ number_format(array_sum($methods)) }})</a>
        @foreach($methods as $name => $amount)
            <a href="{{ $link($section, $byMethod + ['method' => $name]) }}" @if($method === $name) aria-current="true" @endif>{{ $name }} ({{ number_format($amount) }})</a>
        @endforeach
    </nav>
@endif
@if(!$total)
    <section class="panel empty">
        <svg aria-hidden="true"><use href="#{{ $section }}"/></svg>
        <h2>{{ $limited ? 'No matches in the latest 1,000 records' : ($detail ? 'Group unavailable in this sample' : 'No '.strtolower($collector->title()).($method ? ' for '.$method : '').' in this period') }}</h2>
        @if($limited)
            <p>Earlier records may match. <a href="{{ $link('events') }}">Find a retained event by ID</a>.</p>
        @else
            <p>Choose another time range or <a href="{{ $link('health') }}">check capture settings</a>.</p>
        @endif
    </section>
@else
    @if($timed)
        <dl class="history-stats query-stats">
            <div><dt>{{ $jobs ? 'Attempts' : 'Requests' }}</dt><dd>{{ number_format($total) }}</dd></div>
            <div><dt>Average duration</dt><dd>{{ $milliseconds($average) }}</dd></div>
            <div><dt>95th percentile</dt><dd>{{ $milliseconds($p95) }}</dd></div>
            <div><dt>Longest</dt><dd>{{ $milliseconds($longest) }}</dd></div>
        </dl>
    @endif
    @if(isset($ruleSelection))
        @php
            $scope = match (true) {
                $incoming => $groupLabel ?? ($method ? $method.' requests across all routes' : 'All methods and routes'),
                $jobs => $collector->title().' · '.($groupLabel ?? 'All job classes'),
                default => $collector->title().' · '.($groupLabel ?? $method ?? 'All methods'),
            };
        @endphp
        @include('correlateops::report-rule', ['scope' => $scope])
    @elseif($incoming && $detail && !isset($rows[0]['route']) && isset($sections['alert-rules']))
        <p class="signal-rule">This group has no matching route template. Choose a method in All route groups to monitor it across routes.</p>
    @elseif($jobs && $detail && !isset($rows[0]['job_class']) && isset($sections['alert-rules']))
        <p class="signal-rule">The job class is unknown. Open the full report to monitor all job classes.</p>
    @endif
    <section class="panel records query-list collector-list">
        <div class="panel-title">
            <h2>{{ $groupLabel ?? $heading }}</h2>
            @if(!$timed)
                <span>{{ number_format($total) }} {{ $total === 1 ? 'report' : 'reports' }}</span>
            @else
                <nav class="status-tabs" aria-label="Sort results">
                    <a href="{{ $link($section, $byOrder) }}" @if(!$slowest) aria-current="true" @endif>{{ $detail ? 'Newest' : 'Most frequent' }}</a>
                    <a href="{{ $link($section, $byOrder + ['sort' => 'slowest']) }}" @if($slowest) aria-current="true" @endif>Slowest</a>
                </nav>
            @endif
        </div>
        <div class="scroll" tabindex="0" role="region" aria-label="{{ $groupLabel ?? $heading }}">
            <table>
                <thead><tr>
                    @if($detail)
                        <th>Event ID</th><th>{{ $jobs && !$timed ? 'Exception' : 'Result' }}</th>@if($timed)<th>Duration</th>@endif<th>Release</th><th>Occurred</th>
                    @else
                        <th>{{ $column }}</th><th>Count</th>@if($timed)<th>Average</th><th>95th percentile</th><th>Longest</th>@endif<th>Last seen</th>
                    @endif
                </tr></thead>
                <tbody>
                    @foreach($rows as $row)
                        <tr>
                            @if($detail)
                                <th scope="row"><a href="{{ $eventLink($row['id']) }}"><code>{{ $row['id'] }}</code></a></th>
                                <td><span class="mobile-label">Result </span>{{ $row['result'] }}</td>
                                @if($timed)<td>{{ $milliseconds($row['duration']) }}</td>@endif
                                <td>{{ $row['release'] ?? 'No release' }}</td>
                            @else
                                <th scope="row"><a class="group-link" href="{{ $link($section, $range + ['group' => $row['key']] + ($page > 1 ? ['from' => $page] : [])) }}">{{ $row['label'] }}</a></th>
                                <td><span class="mobile-label">Count </span>{{ number_format($row['count']) }}</td>
                                @if($timed)
                                    <td><span class="mobile-label">Avg </span>{{ $milliseconds($row['average']) }}</td>
                                    <td><span class="mobile-label">P95 </span>{{ $milliseconds($row['p95']) }}</td>
                                    <td><span class="mobile-label">Max </span>{{ $milliseconds($row['longest']) }}</td>
                                @endif
                            @endif
                            <td>@include('correlateops::relative-time', ['instant' => $row['when']])</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @include('correlateops::pagination')
    </section>
@endif
