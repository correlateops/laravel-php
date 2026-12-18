@if(!$record)
    <section class="panel empty">
        <h2>Event unavailable</h2>
        <p>This event may have expired or belong to a different service or environment.</p>
        @if($capture->get('correlateops.event_processing') === 'queue')
            <p>Queued events appear after storage. <a href="{{ $link('health', ['queue' => 1]) }}#event-queue">Check the worker</a> and refresh this page.</p>
        @endif
    </section>
@else
    <section class="panel event-facts">
        <div class="panel-title">
            <h2>{{ $record['kind'] }}</h2>
            @include('correlateops::relative-time', ['instant' => $record['when']])
        </div>
        <dl>
            <div><dt>Event ID</dt><dd><code>{{ $record['id'] }}</code></dd></div>
            <div><dt>Recorded at</dt><dd>@include('correlateops::recorded-time', ['instant' => $record['when']])</dd></div>
            @if($record['timeline'])
                <div><dt>Execution</dt><dd><a href="#execution">{{ $record['timeline']['title'] }}</a></dd></div>
            @endif
            @foreach($record['facts'] as $name => $fact)
                <div><dt>{{ $name }}</dt><dd>
                    @if($name === 'Source' && $record['querySource'] && isset($sections['slow-queries']))
                        <a translate="no" href="{{ $link('slow-queries', ['hours' => $hours, 'source' => $record['querySource']['id']]) }}">{{ $fact }}</a>
                    @elseif($record['frames'] !== null && !in_array($name, ['Severity', 'Release'], true))
                        <code translate="no">{{ $fact }}</code>
                    @else
                        {{ $fact }}
                    @endif
                </dd></div>
            @endforeach
        </dl>
        @if(($record['facts']['Name'] ?? null) === 'correlateops.test' && isset($sections['alerts']))
            @if($record['alerts'])
                <p>Test event stored. Open <a href="#related-evidence">Related evidence</a> and confirm that the alert for your rule includes this Event ID.</p>
            @elseif(!isset($range['before_alert']))
                <p>Test event stored. No linked alert yet. If your rule was enabled before this test, run <code>php artisan correlateops:signals</code> and refresh.</p>
                <p><a href="{{ $link('overview', ['setup' => 1]) }}#setup">Review the first alert steps</a></p>
            @endif
        @endif
    </section>
    @if($record['frames'] !== null)
        <section class="panel event-facts failure-trace" aria-labelledby="trace-title">
            <div class="panel-title">
                <h2 id="trace-title">Stack trace</h2>
                @if($record['frames'])<span>Up to 10 calls · Arguments omitted</span>@endif
            </div>
            @if($record['frames'])
                <ol>
                    @foreach($record['frames'] as $frame)
                        <li><code translate="no">{{ $frame }}</code></li>
                    @endforeach
                </ol>
            @else
                <p>No safe stack frames were recorded for this event.</p>
            @endif
            @if(isset($sections['settings']) && $capture->get('correlateops.capture_failure_details') !== true)
                <p><a href="{{ $link('settings') }}#capture_failure_details">{{ isset($record['facts']['Job']) ? 'Record file locations for future job failures' : 'Record Artisan command names and file locations for future exceptions' }}</a></p>
            @endif
        </section>
    @endif
    @if(($record['fingerprint'] && isset($sections['exceptions'])) || ($record['signalKey'] && isset($sections['signals'])) || $record['alerts'] || $record['recoveries'] || isset($range['before_alert']) || isset($range['before_recovery']))
        <section class="panel event-facts">
            <h2 id="related-evidence">Related evidence</h2>
            @if($record['fingerprint'] && isset($sections['exceptions']))
                <p><a href="{{ $link('exceptions', ['fingerprint' => $record['fingerprint'], 'hours' => 168]) }}">Exception history for the last 7 days</a></p>
            @endif
            @if($record['signalKey'] && isset($sections['signals']))
                <p><a href="{{ $link('signals', ['signalId' => $record['signalKey']]) }}">Signal evidence</a></p>
            @endif
            @isset($sections['alerts'])
                @foreach($record['alerts'] as $id)
                    <p><a href="{{ $link('alerts', ['alertId' => $id]) }}">Alert {{ $id }}</a></p>
                @endforeach
            @endisset
            @isset($sections['incidents'])
                @foreach($record['incidents'] as $id)
                    <p><a href="{{ $link('incidents', ['incidentId' => $id, 'view' => 'evidence']) }}">Incident evidence {{ $id }}</a></p>
                @endforeach
                @foreach($record['recoveries'] as $id)
                    <p><a href="{{ $link('incidents', ['incidentId' => $id]) }}">Recovery evidence {{ $id }}</a></p>
                @endforeach
            @endisset
            @foreach(['before_alert' => ['alerts', 'alerts and incidents'], 'before_recovery' => ['incidents', 'recoveries']] as $key => [$target, $label])
                @if(isset($sections[$target]) && (isset($record['next'][$key]) || isset($range[$key])))
                    <nav class="related-pages" aria-label="Related {{ $label }}">
                        @isset($range[$key])
                            <a href="{{ $link('events', array_diff_key($range, [$key => true]) + ['page' => $page]) }}">Newest {{ $label }}</a>
                        @endisset
                        @isset($record['next'][$key])
                            <a href="{{ $link('events', [$key => $record['next'][$key]] + $range + ['page' => $page]) }}">Older {{ $label }}</a>
                        @endisset
                    </nav>
                @endif
            @endforeach
        </section>
    @endif
    @if($record['timeline'])
        @include('correlateops::execution-timeline', ['timeline' => $record['timeline']])
    @endif
@endif
