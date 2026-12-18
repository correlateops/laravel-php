@if($section !== 'overview' && $pages > 1)
    <nav class="pagination" aria-label="Pages">
        @if($page > 1)<a href="{{ $link($section, $group + $range + ['page' => $page-1]) }}">Previous</a>@endif
        Page {{ $page }} of {{ $pages }}
        @if($page < $pages)<a href="{{ $link($section, $group + $range + ['page' => $page+1]) }}">Next</a>@endif
    </nav>
@endif
