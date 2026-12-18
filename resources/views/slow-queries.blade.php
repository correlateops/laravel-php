@php
    $labels = ['mysql' => 'MySQL', 'mariadb' => 'MariaDB', 'pgsql' => 'PostgreSQL', 'sqlite' => 'SQLite', 'sqlsrv' => 'SQL Server', 'other' => 'Other'];
    $driver = $queryFilters['driver'] ?? null;
    $slowest = isset($queryFilters['sort']);
    $milliseconds = static fn ($value) => rtrim(rtrim(number_format($value, 3), '0'), '.').' ms';
    $byDriver = array_diff_key($range, ['driver' => true]);
    $byOrder = array_diff_key($range, ['sort' => true]);
    $bySource = array_diff_key($range, ['source' => true]);
    $filtered = isset($queryFilters['source']);
    $sourceName = static fn ($label, $id) => isset($ambiguous[$label]) ? $label.' · '.substr($id, 0, 8) : $label;
@endphp
@if(!$enabled || $capture->get('correlateops.capture_slow_queries') !== true)
    <p class="notice">Slow query capture is off. Retained executions are still visible. @if($enabled && isset($sections['settings']))<a href="{{ $link('settings') }}#capture_slow_queries">Edit capture settings</a>@else<a href="{{ $link('health') }}">Check capture settings</a>@endif</p>
@elseif($threshold === null)
    <p class="notice">Choose a positive minimum duration for slow queries in Settings.</p>
@else
    <p class="signal-rule">Current capture threshold <strong>{{ number_format($threshold) }} ms</strong> or longer. Each execution counts separately.
        @if($capture->get('correlateops.capture_query_sources') !== true && isset($sections['settings']))
            <a href="{{ $link('settings') }}#capture_query_sources">Set up query sources</a>
        @endif
    </p>
@endif
@if($limited)
    <p class="notice">Showing the latest 1,000 slow executions in this period. Filters and statistics use this sample.</p>
@endif
@if($filtered)
    <div class="source-filter">
        <span>Source @if($activeSource)<code translate="no">{{ $sourceName($activeSource, $queryFilters['source']) }}</code>@else unavailable in this period @endif</span>
        <a href="{{ $link('slow-queries', $bySource) }}">Clear source</a>
    </div>
@endif
@if($skipped)
    <p class="notice">{{ number_format($skipped) }} {{ $skipped === 1 ? 'record was' : 'records were' }} excluded because of incomplete or invalid data.</p>
@endif
@if(!$total)
    <section class="panel empty">
        <svg aria-hidden="true"><use href="#slow-queries"/></svg>
        <h2>{{ $limited ? 'No matches in the latest 1,000 slow executions' : 'No slow queries'.($filtered ? ' from this source' : '').($driver ? ' for '.$labels[$driver] : '').' in this period' }}</h2>
        @if($limited)
            <p>Earlier records may match.
                @if($driver)<a href="{{ $link('slow-queries', $byDriver) }}">Show all drivers</a> or @endif
                <a href="{{ $link('events') }}">Find a retained event by ID</a>.
            </p>
        @elseif($driver)
            <p><a href="{{ $link('slow-queries', $byDriver) }}">Show all drivers</a> or choose a longer time range.</p>
        @elseif($filtered)
            <p>Clear the source filter or choose a longer time range. Older events may have expired.</p>
        @elseif(!$enabled || $capture->get('correlateops.capture_slow_queries') !== true)
            <p>Enable slow query capture to record future executions.</p>
        @else
            <p>Choose a longer time range or <a href="{{ $link('health') }}">check capture settings</a>.</p>
        @endif
    </section>
@else
    <dl class="history-stats query-stats">
        <div><dt>Executions</dt><dd>{{ number_format($total) }}</dd></div>
        <div><dt>Average duration</dt><dd>{{ $milliseconds($average) }}</dd></div>
        <div><dt>95th percentile</dt><dd>{{ $milliseconds($p95) }}</dd></div>
        <div><dt>Longest</dt><dd>{{ $milliseconds($longest) }}</dd></div>
    </dl>
    @isset($ruleSelection)
        @include('correlateops::report-rule', [
            'scope' => ($driver ? $labels[$driver] : 'All drivers').' · '.($filtered ? 'Rules include all sources' : 'All sources'),
        ])
    @endisset
    <div class="panels">
        <section class="panel activity query-activity">
            @php
                $step = (int) ceil(max($buckets) / 4);
                $span = $end - $start;
                $boundaries = $clock->boundaries($start, $end, count($buckets));
                $format = $span > 86400 ? 'M j' : ($span < 240 ? 'H:i:s' : 'H:i');
            @endphp
            <div class="panel-title">
                <h2>Query frequency</h2>
                <span>{{ $clock->timezone }}</span>
            </div>
            <div class="chart">
                <div class="scale" aria-hidden="true">@foreach(range(4, 0) as $tick)<span>{{ $tick * $step }}</span>@endforeach</div>
                <svg role="img" aria-label="Slow executions in 24 intervals. Peak {{ max($buckets) }} per interval." viewBox="0 0 600 160" preserveAspectRatio="none">
                    @foreach(range(0, 4) as $tick)
                        <path d="M0 {{ $tick * 40 }}H600" class="gridline" vector-effect="non-scaling-stroke"/>
                    @endforeach
                    @foreach($buckets as $index => $count)
                        @php($height = $count * 40 / $step)
                        <g>
                            <title>{{ $boundaries[$index] }} · {{ $count }} {{ $count === 1 ? 'execution' : 'executions' }}</title>
                            <rect x="{{ $index * 25 + 3 }}" y="{{ 160 - $height }}" width="19" height="{{ $height }}" rx="2" fill="currentColor"/>
                            <rect x="{{ $index * 25 }}" width="25" height="160" fill="transparent"/>
                        </g>
                    @endforeach
                </svg>
                <div class="times" aria-hidden="true">@foreach(range(0, 4) as $i)<span>{{ $clock->local($start + intdiv($i * $span, 4))->format($format) }}</span>@endforeach</div>
            </div>
            @include('correlateops::intervals', ['unit' => 'Executions'])
        </section>
        <section class="panel query-drivers">
            <h2>Database driver</h2>
            <nav aria-label="Filter by database driver">
                <a href="{{ $link('slow-queries', $byDriver) }}" @if(!$driver) aria-current="true" @endif>
                    All drivers <span>{{ number_format(array_sum($drivers)) }}</span>
                </a>
                @foreach($drivers as $name => $count)
                    <a href="{{ $link('slow-queries', $byDriver + ['driver' => $name]) }}" @if($driver === $name) aria-current="true" @endif>
                        {{ $labels[$name] }} <span>{{ number_format($count) }}</span>
                    </a>
                @endforeach
            </nav>
        </section>
    </div>
    @if($frequent)
        <nav class="panel frequent-sources" aria-labelledby="frequent-sources">
            <div class="panel-title">
                <h2 id="frequent-sources">Frequent sources</h2>
                <span>Up to five locations with repeat executions</span>
            </div>
            @foreach($frequent as $id => $source)
                <a href="{{ $link('slow-queries', $bySource + ['source' => $id]) }}">
                    <code translate="no">{{ $sourceName($source['label'], $id) }}</code>
                    <strong>{{ number_format($source['count']) }} executions</strong>
                    <span>{{ $milliseconds($source['duration']) }} total</span>
                    <span aria-hidden="true">→</span>
                </a>
            @endforeach
        </nav>
    @endif
    <section class="panel records history query-list">
        <div class="panel-title">
            <h2>{{ $driver ? $labels[$driver].' executions' : 'Captured executions' }}</h2>
            <nav class="status-tabs" aria-label="Sort executions">
                <a href="{{ $link('slow-queries', $byOrder) }}" @if(!$slowest) aria-current="true" @endif>Newest</a>
                <a href="{{ $link('slow-queries', $byOrder + ['sort' => 'slowest']) }}" @if($slowest) aria-current="true" @endif>Slowest</a>
            </nav>
        </div>
        @foreach($rows as $row)
            @php($location = $row['source'] ? $sourceName($row['source']['label'], $row['source']['id']) : null)
            <details>
                <summary>
                    <strong>{{ $milliseconds($row['duration']) }}</strong>
                    <svg class="duration-bar" viewBox="0 0 100 6" preserveAspectRatio="none" aria-hidden="true">
                        <rect width="100" height="6" rx="2" fill="var(--edge)"/>
                        <rect width="{{ round($row['duration'] / $longest * 100, 2) }}" height="6" rx="2" fill="currentColor"/>
                    </svg>
                    <span>{{ $labels[$row['driver']] }}</span>
                    @if($row['source'])
                        <span class="query-location" translate="no">{{ $location }}</span>
                    @else
                        <span class="version">{{ $row['release'] ?? 'No release' }}</span>
                    @endif
                    @php($occurred = $clock->local($row['when']))
                    <time datetime="{{ $occurred->format('c') }}">{{ $occurred->format('M j, H:i:s') }}</time>
                    <svg aria-hidden="true"><use href="#down"/></svg>
                </summary>
                <dl>
                    @if($row['source'] && !$filtered)
                        <div><dt>Source</dt><dd><a href="{{ $link('slow-queries', $bySource + ['source' => $row['source']['id']]) }}">Filter by <span translate="no">{{ $location }}</span></a></dd></div>
                    @endif
                    <div><dt>Event ID</dt><dd><a href="{{ $eventLink($row['id']) }}"><code>{{ $row['id'] }}</code></a></dd></div>
                    <div><dt>Recorded at</dt><dd>{{ $clock->exact($row['when']) }}</dd></div>
                    <div><dt>Release</dt><dd>{{ $row['release'] ?? 'No release recorded' }}</dd></div>
                </dl>
            </details>
        @endforeach
        @include('correlateops::pagination')
    </section>
    <p>Durations cover captured slow executions only. SQL and bindings are never recorded. A source can run several queries. Check the release when comparing line numbers.</p>
@endif
