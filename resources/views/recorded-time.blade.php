@php($recorded = $clock->observedAt($instant, time()))
@if($recorded !== null)
    <time datetime="{{ $clock->local($recorded)->format('c') }}">{{ $clock->exact($recorded) }}</time>
@else
    Time unavailable
@endif
