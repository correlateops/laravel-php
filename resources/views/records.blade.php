@php($isEvents = $section === 'events')
<section class="panel records">
    <div class="panel-title">
        <h2>{{ $isEvents ? 'Recorded events' : ($section === 'overview' ? 'Recent exceptions' : 'Exception groups') }}</h2>
        @if($section === 'overview' && isset($sections['exceptions']))
            <a href="{{ $link('exceptions', $range) }}" aria-label="View groups on the Exceptions page for this period">View groups <svg aria-hidden="true"><use href="#arrow"/></svg></a>
        @endif
    </div>
    @if(!$rows)
        <div class="empty">
            <svg aria-hidden="true"><use href="#events"/></svg>
            @if($limited && $section === 'overview')
                <h3>No exceptions in the latest 1,000 events</h3>
                <p>Earlier exceptions may still appear on the Exceptions page for this period.</p>
            @else
                <h3>{{ $limited ? 'No matches in the latest 1,000 '.$sampleUnit : 'No '.($isEvents ? 'events' : 'exceptions').' recorded in this period' }}</h3>
                <p>Choose a longer time range or <a href="{{ $link('health') }}">check capture settings</a>.</p>
            @endif
        </div>
    @else
        <div class="scroll" tabindex="0" role="region" aria-label="{{ $isEvents ? 'Recorded events' : 'Exception groups' }}">
            <table>
                <thead><tr>
                    <th>{{ $isEvents ? 'Event type' : 'Exception' }}</th>
                    <th>{{ $isEvents ? 'Event ID' : 'Occurrences' }}</th>
                    <th>{{ $isEvents ? 'Release' : 'Latest release' }}</th>
                    <th>{{ $isEvents ? 'Occurred' : 'Last seen' }}</th>
                </tr></thead>
                <tbody>
                    @foreach($rows as $row)
                        <tr>
                            <th scope="row">
                                @if($row['group'] && isset($sections['exceptions']))<a class="group-link" href="{{ $link('exceptions', ['hours' => $hours, 'fingerprint' => $row['group']] + ($page > 1 ? ['from' => $page] : [])) }}">@endif
                                @if($isEvents)
                                    {{ $row['kind'] }}
                                    @if($row['job'] ?? $row['class'] ?? null)
                                        <small class="failure-label" translate="no">{{ $row['job'] ?? $row['class'] }}</small>
                                    @endif
                                    @if($row['command'] ?? null)<small class="failure-label" translate="no">{{ $row['command'] }}</small>@endif
                                @else
                                    <div class="exception">
                                        <svg aria-hidden="true"><use href="#exceptions"/></svg>
                                        <div>{{ $row['class'] ?? 'Unknown exception' }}
                                            @if($row['route'] ?? $row['command'] ?? null)<small>{{ $row['route'] ?? $row['command'] }}</small>@endif
                                        </div>
                                    </div>
                                @endif
                                @if($row['group'] && isset($sections['exceptions']))</a>@endif
                            </th>
                            <td>@if($isEvents)<a href="{{ $link('events', $range + ['event' => $row['id'], 'page' => $page]) }}"><code>{{ $row['id'] }}</code></a>@else{{ $row['count'] }}<span class="mobile-label"> {{ $row['count'] === 1 ? 'occurrence' : 'occurrences' }}</span>@endif</td>
                            <td>@if($row['release'] !== null)<span class="version">{{ $row['release'] }}</span>@else—@endif</td>
                            <td>@include('correlateops::relative-time', ['instant' => $row['when']])</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @include('correlateops::pagination')
    @endif
</section>
