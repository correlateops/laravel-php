@php($batch = \CorrelateOps\LaravelPhp\Signals\SignalDetector::BATCH)
<span @class(['attention' => $detection['pending'] > $batch])>{{ $detection['pending'] > $batch ? $batch.'+' : $detection['pending'] }} waiting</span>
@if(isset($detection['invalid']))
    <span class="attention">{{ $detection['invalid'] > $batch ? $batch.'+' : $detection['invalid'] }} awaiting repair</span>
@endif
<span>Last success @if($detection['last'])@include('correlateops::relative-time', ['instant' => $detection['last']])@else unavailable @endif</span>
