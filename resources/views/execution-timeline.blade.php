<section class="panel event-facts" id="execution" aria-labelledby="execution-title" tabindex="-1">
    <h2 id="execution-title">{{ $timeline['title'] }}</h2>
    @if(!$timeline['rows'])
        <p>No later events are available. The previous event may have expired.</p>
    @elseif(count($timeline['rows']) === 1 && $timeline['rows'][0]['id'] === $record['id'] && !isset($range['after_event']) && !$timeline['next'])
        <p>Only this event is available. Other events may have expired or been filtered out.</p>
    @else
        <p>Captured events in time order. Filters and retention can leave gaps.</p>
        @php($origin = array_intersect_key($range, ['hours' => true, 'kind' => true, 'after_event' => true, 'origin' => true]) + ['page' => $page])
        <ol class="execution-list" role="list">
            @foreach($timeline['rows'] as $row)
                @php($current = $row['id'] === $record['id'])
                <li @if($current) aria-current="true" @endif>
                    <span class="execution-clock" translate="no">{{ $row['when'] !== null ? $clock->local($row['when'])->format('H:i:s.v') : '—' }}</span>
                    @if($current)
                        <span class="execution-event">
                            <b>{{ $row['kind'] }}</b> <span class="execution-selected">Selected</span>
                            @if($row['summary'])<span class="execution-summary" translate="no">{{ $row['summary'] }}</span>@endif
                        </span>
                    @else
                        <a class="execution-event" href="{{ $link('events', ['event' => $row['id']] + $origin) }}">
                            <b>{{ $row['kind'] }}</b>
                            @if($row['summary'])<span class="execution-summary" translate="no">{{ $row['summary'] }}</span>@endif
                        </a>
                    @endif
                    @include('correlateops::relative-time', ['instant' => $row['when']])
                </li>
            @endforeach
        </ol>
    @endif
    @if($timeline['next'] || isset($range['after_event']))
        <nav class="related-pages" aria-label="Timeline pages">
            @isset($range['after_event'])
                <a href="{{ $link('events', array_diff_key($range, ['after_event' => true]) + ['page' => $page]) }}#execution">First events</a>
            @endisset
            @if($timeline['next'])
                <a href="{{ $link('events', ['after_event' => $timeline['next']] + $range + ['page' => $page]) }}#execution">Later events</a>
            @endif
        </nav>
    @endif
</section>
