<small class="rule-error" id="{{ $errorPrefix.$field }}" role="alert">
    {{ $issues[$field] }}
    @if(($filters[$field] ?? null) === '[removed]')
        For privacy, the previous value was removed. Replace it or clear the field.
    @endif
</small>
