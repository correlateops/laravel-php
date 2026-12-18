@if($clock->validStoredTime($closedAt))
    @include('correlateops::relative-time', ['instant' => $closedAt])
@else
    Time unavailable
@endif
