<section class="panel diagnosis" aria-label="Installation">
    <div class="panel-title">
        <h2 id="setup-checks">Setup checks</h2>
        @isset($sections['overview'])
            <a href="{{ $link('overview', ['setup' => 1]) }}#setup">Show setup checklist</a>
        @endisset
    </div>
    @php
        $warnings = array_filter($diagnosis->checks, static fn ($check, $id) => $check['status'] === 'unavailable'
            && (str_ends_with($id, '_revision') || $id === 'other_settings'), ARRAY_FILTER_USE_BOTH);
    @endphp
    @if(($diagnosis->checks['settings']['status'] ?? null) === 'unavailable')
        <p class="notice" role="alert">
            <strong>Settings unavailable.</strong> {{ $diagnosis->checks['settings']['message'] }}
            {{ $diagnosis->checks['settings']['action'] }}
        </p>
    @elseif($warnings)
        <p class="notice" role="status">
            @foreach($warnings as $warning)
                <strong>{{ $warning['label'] }}</strong> · {{ $warning['message'] }}
            @endforeach
            {{ reset($warnings)['action'] }}
        </p>
    @endif
    <details @if(!$diagnosis->ok()) open @endif>
        <summary>
            <span @class(['needs-action' => !$diagnosis->ok()])>{{ $diagnosis->ok() ? 'Required checks passed' : 'Review required checks' }}</span>
            <svg aria-hidden="true"><use href="#down"/></svg>
        </summary>
        <p>Run <code>php artisan correlateops:doctor --json</code> for a deployment report.</p>
        <dl>
            @foreach($diagnosis->checks as $check)
                <div>
                    <dt>{{ $check['label'] }} <small>{{ $check['required'] ? 'Required' : 'Optional' }}</small></dt>
                    <dd @class(['needs-action' => $check['status'] === 'unavailable'])>{{ ucfirst($check['status']) }}</dd>
                    <dd>{{ $check['message'] }} {{ $check['action'] }}</dd>
                </div>
            @endforeach
        </dl>
    </details>
</section>
