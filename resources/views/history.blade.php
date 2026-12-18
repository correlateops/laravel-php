@if(isset($signal) && !$rows)
    <section class="panel empty">
        <h2>No matching evidence is available</h2>
        <p>The recorded count is {{ number_format($total) }}. Events may have expired or their evidence links may be missing.</p>
    </section>
@elseif(!$rows)
    <section class="panel empty">
        <h2>No occurrences found in this period</h2>
        <p>Choose a longer time range or return to <a href="{{ $link('exceptions', $range) }}">exception groups</a>. Older events may have expired.</p>
    </section>
@else
    <dl class="history-stats">
        <div><dt>Occurrences</dt><dd>{{ number_format($total) }}</dd></div>
        @isset($signal)
            @php($severity = $incident->severity ?? $alert->severity ?? $signal->severity)
            <div><dt>Severity</dt><dd><span class="severity {{ $severity }}">{{ ucfirst($severity) }}</span></dd></div>
        @else
            <div><dt>Releases</dt><dd>{{ $releaseCount ?: 'Unknown' }}</dd></div>
        @endisset
        <div><dt>First seen</dt><dd>@include('correlateops::relative-time', ['instant' => $firstSeen])</dd></div>
        <div><dt>Last seen</dt><dd>@include('correlateops::relative-time', ['instant' => $lastSeen])</dd></div>
    </dl>
    @if(isset($retained) && $retained < $total)
        <p class="notice">Retained evidence · {{ number_format($retained) }} of {{ number_format($total) }} events. Some records may have expired.</p>
    @endif
    <section class="panel records history">
        <div class="panel-title"><h2>{{ isset($incident) ? 'Evidence at declaration' : (isset($alert) ? 'Alert evidence' : (isset($signal) ? 'Signal evidence' : 'Occurrence history')) }}</h2><span>Newest first · {{ $clock->timezone }}</span></div>
        @foreach($rows as $row)
            <details @if($loop->first) open @endif>
                <summary>
                    @if($row['when'] !== null)
                        @php($occurred = $clock->local($row['when']))
                        <time datetime="{{ $occurred->format('c') }}">{{ $occurred->format('M j, H:i:s P') }}</time>
                    @else
                        <span>Time unavailable</span>
                    @endif
                    <span class="version">{{ $row['release'] ?? 'No release' }}</span>
                    <code>{{ $row['command'] ?? $row['job'] ?? $row['route'] ?? 'No route recorded' }}</code>
                    <svg aria-hidden="true"><use href="#down"/></svg>
                </summary>
                <dl>
                    <div><dt>Event ID</dt><dd><a href="{{ $eventLink($row['id']) }}"><code>{{ $row['id'] }}</code></a></dd></div>
                    @if($row['command'])
                        <div><dt>{{ $row['scheduled'] ? 'Scheduled command' : 'Reporting command' }}</dt><dd><code translate="no">{{ $row['command'] }}</code></dd></div>
                    @endif
                    @if($row['job'])
                        <div><dt>Job</dt><dd><code translate="no">{{ $row['job'] }}</code></dd></div>
                        @if($row['class'])<div><dt>Exception</dt><dd><code translate="no">{{ $row['class'] }}</code></dd></div>@endif
                    @endif
                    @if($row['origin'])
                        <div><dt>Source file</dt><dd><code translate="no">{{ $row['origin'] }}</code></dd></div>
                    @elseif($row['applicationCall'])
                        <div><dt>Application call</dt><dd><code translate="no">{{ $row['applicationCall'] }}</code></dd></div>
                    @endif
                    @if($row['frames'])
                        <div>
                            <dt>Stack frames</dt>
                            <dd>
                                <ol>
                                    @foreach($row['frames'] as $frame)
                                        <li><code translate="no">{{ $frame }}</code></li>
                                    @endforeach
                                </ol>
                            </dd>
                        </div>
                    @endif
                </dl>
            </details>
        @endforeach
        @include('correlateops::pagination')
    </section>
@endif
