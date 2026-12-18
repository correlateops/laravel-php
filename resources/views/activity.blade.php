@php
    $step = max(1, (int) ceil(max($buckets) / 4));
    $points = [];
    foreach ($buckets as $i => $value) {
        $points[] = round($i * 600 / 47, 2).','.round(160 - $value * 40 / $step, 2);
    }
    $offset = 0;
    $span = $end - $start;
    $boundaries = $clock->boundaries($start, $end, count($buckets));
    $format = $span > 86400 ? 'M j' : ($span < 240 ? 'H:i:s' : 'H:i');
@endphp
<div class="panels">
    <section class="panel activity">
        <div class="panel-title"><h2>Event activity</h2><span>{{ $clock->timezone }}</span></div>
        <div class="total"><strong>{{ number_format($total) }}</strong> {{ $total === 1 ? 'event' : 'events' }}</div>
        <div class="chart">
            <div class="scale" aria-hidden="true">@foreach(range(4, 0) as $tick)<span>{{ $tick * $step }}</span>@endforeach</div>
            <svg role="img" aria-label="Events recorded in 48 intervals. Peak {{ max($buckets) }} per interval." viewBox="0 0 600 160" preserveAspectRatio="none">
                <defs><linearGradient id="wash" x1="0" x2="0" y1="0" y2="1">
                    <stop stop-color="currentColor" stop-opacity=".25"/><stop offset="1" stop-color="currentColor" stop-opacity=".015"/>
                </linearGradient></defs>
                @foreach(range(0, 4) as $tick)
                    <path d="M0 {{ $tick * 40 }}H600" class="gridline" vector-effect="non-scaling-stroke"/>
                @endforeach
                <polygon points="0,160 {{ implode(' ', $points) }} 600,160" fill="url(#wash)"/>
                <polyline points="{{ implode(' ', $points) }}" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linejoin="round" vector-effect="non-scaling-stroke"/>
                @foreach($buckets as $i => $value)
                    <rect x="{{ $i * 600 / 47 - 6.4 }}" width="12.8" height="160" fill="transparent">
                        <title>{{ $boundaries[$i] }} · {{ $value }} events</title>
                    </rect>
                @endforeach
            </svg>
            <div class="times" aria-hidden="true">@foreach(range(0, 4) as $i)<span>{{ $clock->local($start + intdiv($i * $span, 4))->format($format) }}</span>@endforeach</div>
        </div>
        @include('correlateops::intervals', ['unit' => 'Events'])
    </section>
    <section class="panel breakdown">
        <div class="panel-title"><h2>Event types</h2></div>
        <div class="distribution">
            <svg class="donut" viewBox="0 0 100 100" aria-hidden="true">
                <circle cx="50" cy="50" r="41" class="track"/>
                @foreach($counts as $kind => $number)
                    @php($length = $number * 100 / $total)
                    <circle cx="50" cy="50" r="41" pathLength="100" class="series-{{ $loop->index }}"
                        stroke-dasharray="{{ max(.1, $length - (count($counts) > 1 ? .65 : 0)) }} 100" stroke-dashoffset="{{ -$offset }}"/>
                    @php($offset += $length)
                @endforeach
            </svg>
            <ul>
                @forelse($counts as $kind => $number)
                    <li class="series-{{ $loop->index }}">
                        @php([$destination, $options] = \CorrelateOps\LaravelPhp\EventCatalog::destination($kind))
                        @if(isset($sections[$destination]))
                            <a href="{{ $link($destination, $range + $options) }}">{{ $kind }}</a>
                        @else
                            <span>{{ $kind }}</span>
                        @endif
                        <strong>{{ number_format($number) }}</strong>
                    </li>
                @empty
                    <li>No events yet</li>
                @endforelse
            </ul>
        </div>
    </section>
</div>
