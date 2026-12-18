@if(is_int($instant) || $clock->observedAt($instant, time()) !== null)
    <time data-relative datetime="{{ $clock->local($instant)->format('c') }}">{{ $clock->exact($instant) }}</time>
@else
    Time unavailable
@endif
