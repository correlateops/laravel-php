@php
    $current = $draft['definition'] ?? $definition;
    $issues = $draft['errors'] ?? [];
    $errorPrefix = 'rule-error-'.($rule->public_id ?? 'new').'-';
    $hintId = 'route-hint-'.($rule->public_id ?? 'new');
    $validation = static fn ($field) => isset($issues[$field])
        ? new \Illuminate\View\ComponentAttributeBag(['aria-invalid' => 'true', 'aria-describedby' => $errorPrefix.$field])
        : '';
    $monitor = $current->monitor ?? ($rule || !$monitors ? 'signal' : 'slow_query');
    $filters = $current->conditions ?? [];
    $all = implode(' ', array_keys($monitorLabels));
    $ordinary = implode(' ', array_diff(array_keys($monitorLabels), ['missing', 'storage', 'capture']));
    $fields = \CorrelateOps\LaravelPhp\Alerts\MonitorRule::FIELDS;
    $choices = [
        'driver' => ['Database driver', ['pgsql'=>'PostgreSQL','mysql'=>'MySQL','mariadb'=>'MariaDB','sqlite'=>'SQLite','sqlsrv'=>'SQL Server','other'=>'Other']],
        'method' => ['HTTP method', [...\CorrelateOps\LaravelPhp\HttpMethod::ALL, 'OTHER']],
        'outcome' => ['Job outcome', ['succeeded','released','failed']],
        'level' => ['Log level', ['debug','info','notice','warning','error','critical','alert','emergency']],
        'event_severity' => ['Event severity', array_column(\CorrelateOps\LaravelPhp\EventSeverity::cases(), 'value')],
    ];
    $texts = [
        'route' => ['Route template', 'orders/{order}'], 'status' => ['Status code or range', '503 or 5xx'],
        'job_class' => ['Job class', 'App\Jobs\ProcessPayment'], 'exception_class' => ['Exception class', 'RuntimeException'],
        'fingerprint' => ['Fingerprint', 'v1:…'], 'event_name' => ['Event name', 'checkout.started'],
    ];
    $keyFor = static fn ($field) => implode(' ', array_keys(array_filter($fields, static fn ($keys) => in_array($field, $keys, true))));
@endphp
<form class="rule-form monitor-form" method="post" autocomplete="off" @if(isset($draft['definition'])) data-draft @endif action="{{ $link('rules.save', $rule ? ['ruleId' => $rule->public_id, 'page' => $page] : []) }}">
    @csrf
    @isset($initialPreview)
        <div class="rule-preview" data-report-preview role="status" tabindex="-1">
            <strong>@include('correlateops::rule-counts', ['preview' => $initialPreview])</strong>
            <p>
                {{ $ranges[$initialPreview['hours']] }} ·
                @if($monitor === 'slow_query')
                    {{ $choices['driver'][1][$filters['driver'] ?? ''] ?? 'All drivers' }} · All sources
                @elseif($monitor === 'slow_request')
                    {{ $filters['method'] ?? 'All methods' }} <code>{{ $filters['route'] ?? 'All routes' }}</code>
                @elseif(in_array($monitor, ['failed_job', 'slow_job'], true))
                    {{ $monitorLabels[$monitor] }} · <code>{{ $filters['job_class'] ?? 'All job classes' }}</code> ·
                    {{ $monitor === 'failed_job' ? 'All exception types' : 'All outcomes' }}
                @else
                    {{ $monitorLabels[$monitor] }} · {{ $filters['method'] ?? 'All methods' }} ·
                    @if(($filters['status'] ?? null) === 'connection')
                        Connection failure
                    @elseif(isset($filters['status']))
                        HTTP {{ $filters['status'] }}
                    @else
                        {{ $monitor === 'http_failure' ? 'All failures' : 'All statuses' }}
                    @endif
                @endif
            </p>
            @if($initialPreview['limited'])<p>Limited to the newest 1,000 events of this type.</p>@endif
            <p>One match qualifies a {{ $current->minutes }}-minute window. The rule only checks new events after you enable it.</p>
        </div>
    @endisset
    @if($monitors)
        <noscript><p class="notice">All filters are shown. Only filters for your selected monitor apply. Preview matches to check the rule before saving.</p></noscript>
    @endif
    @if($rule)<input type="hidden" name="version" value="{{ $draft['version'] ?? $rule->version }}">@endif
    <label>Rule name
        <input required maxlength="80" name="name" value="{{ $draft['name'] ?? $rule->name ?? $initialName ?? '' }}" placeholder="Checkout latency" {{ $validation('name') }}>
        @includeWhen(isset($issues['name']), 'correlateops::rule-error', ['field' => 'name'])
    </label>
    @if($monitors)
        <label>Monitor
            <select name="monitor" {{ $validation('monitor') }}>
                @foreach($monitorLabels + ['signal' => 'Repeated exception Signals'] as $value => $label)
                    <option value="{{ $value }}" @selected($monitor === $value)>{{ $label }}</option>
                @endforeach
            </select>
            @includeWhen(isset($issues['monitor']), 'correlateops::rule-error', ['field' => 'monitor'])
        </label>
        <label data-for="{{ $all }}">Description (optional)
            <input name="description" maxlength="240" value="{{ $current->description ?? '' }}" placeholder="What should the responder check?" {{ $validation('description') }}>
            @includeWhen(isset($issues['description']), 'correlateops::rule-error', ['field' => 'description'])
        </label>
        @foreach($captureHints as $value => $guidance)
            <small data-for="{{ $value }}" class="capture-hint" aria-live="polite"
                   @if($guidance->duration) data-minimum="{{ $guidance->duration }}" @endif
                   @if($guidance->levels) data-levels="{{ json_encode($guidance->levels) }}" @endif>
                @if($guidance->hint)<span class="capture-info" @if($guidance->warns($filters)) hidden @endif>{{ $guidance->hint }}</span>@endif
                <span class="capture-gap" @if(!$guidance->warns($filters)) hidden @endif>{{ $guidance->message }}</span>
                @if($guidance->field && isset($sections['settings']))
                    <a href="{{ $link('settings') }}#{{ $guidance->field }}" target="_blank" rel="noopener" aria-label="Edit capture settings in a new tab">Edit capture settings ↗</a>
                @endif
            </small>
        @endforeach
        <small data-for="capture">Checks for disabled capture and new delivery losses. Loss counts require a separate metrics store.</small>
        <small data-for="storage">Checks retention settings, events eligible for pruning and recorded write failures. Protected evidence is excluded.</small>
        <small data-for="missing">Alert when a named custom event stops arriving. The waiting period starts on enable.</small>
        <fieldset class="monitor-grid" data-for="{{ $ordinary }} missing">
            <legend>Match all selected filters</legend>
            @foreach($choices as $key => [$label, $items])
                <label data-for="{{ $keyFor($key) }}">{{ $label }}
                    <select name="{{ $key }}" {{ $validation($key) }}>
                        <option value="">Any</option>
                        @foreach($items as $index => $text)
                            @php($val = is_int($index) ? $text : $index)
                            <option value="{{ $val }}" @selected(($filters[$key] ?? null) === $val)>{{ ucfirst($text) }}</option>
                        @endforeach
                    </select>
                    @includeWhen(isset($issues[$key]), 'correlateops::rule-error', ['field' => $key])
                </label>
            @endforeach
            @foreach($texts as $key => [$label, $example])
                <label data-for="{{ $keyFor($key) }}" @class(['wide' => $key !== 'status'])>{{ $label }}
                    <input spellcheck="false" name="{{ $key }}" value="{{ $filters[$key] ?? '' }}" placeholder="{{ $example }}" maxlength="200"
                        @if($key === 'route' && !isset($issues['route'])) aria-describedby="{{ $hintId }}" @endif {{ $validation($key) }}>
                    @includeWhen(isset($issues[$key]), 'correlateops::rule-error', ['field' => $key])
                </label>
            @endforeach
            @unless(isset($issues['route']))
                <small class="wide" data-for="{{ $keyFor('route') }}" id="{{ $hintId }}">Use the exact Laravel route template. For example, <code>demo/orders/{order}</code> matches every order ID. Omit wildcards and query strings.</small>
            @endunless
            <small class="wide" data-for="http_failure">Use 4xx, 5xx, an exact code or “connection” for a failed connection.</small>
            <label data-for="{{ $keyFor('duration') }}">Longer than (ms)
                <input type="number" min="1" max="86400000" inputmode="numeric" name="duration" value="{{ $filters['duration'] ?? '' }}" placeholder="Any duration" {{ $validation('duration') }}>
                @includeWhen(isset($issues['duration']), 'correlateops::rule-error', ['field' => 'duration'])
            </label>
        </fieldset>
        <div class="monitor-grid" data-for="{{ $all }}">
            <label data-for="{{ $ordinary }}">Occurrences
                <input type="number" inputmode="numeric" name="threshold" min="1" max="100000" required value="{{ $current->threshold ?? 1 }}" {{ $validation('threshold') }}>
                @includeWhen(isset($issues['threshold']), 'correlateops::rule-error', ['field' => 'threshold'])
            </label>
            <label>Window (min)
                <input type="number" inputmode="numeric" name="minutes" min="1" max="1440" required value="{{ $current->minutes ?? 10 }}" {{ $validation('minutes') }}>
                @includeWhen(isset($issues['minutes']), 'correlateops::rule-error', ['field' => 'minutes'])
            </label>
        </div>
        <small data-for="{{ $ordinary }}">Counts matching events in fixed UTC windows. Leave filters empty to include all events from this monitor.</small>
    @endif
    @if(!$monitors && isset($captureHints['signal']))
        <small class="capture-gap">
            {{ $captureHints['signal']->message }}
            @if($captureHints['signal']->field && isset($sections['settings']))
                <a href="{{ $link('settings') }}#capture_exceptions">Edit capture settings</a>
            @endif
        </small>
    @endif
    <label data-for="signal">Minimum Signal severity
        <select name="minimum" {{ $validation('minimum') }}>
            <option value="medium">Medium or High</option>
            <option value="high" @selected(($draft['minimum'] ?? $rule->minimum ?? '') === 'high')>High only</option>
        </select>
        @includeWhen(isset($issues['minimum']), 'correlateops::rule-error', ['field' => 'minimum'])
    </label>
    <small data-for="signal">Medium starts at 3 matching exceptions in 15 minutes. High starts at 10. Uses the host’s Alert webhook if enabled.</small>
    <label>Alert severity
        <select name="severity" {{ $validation('severity') }}>
            @foreach(['medium', 'high', 'critical'] as $value)
                <option value="{{ $value }}" @selected(($draft['severity'] ?? $rule->severity ?? 'high') === $value)>{{ ucfirst($value) }}</option>
            @endforeach
        </select>
        @includeWhen(isset($issues['severity']), 'correlateops::rule-error', ['field' => 'severity'])
    </label>
    @if($monitors)
        <div data-for="{{ $all }}" class="monitor-options">
            <div class="monitor-timing">
                <label>Cooldown (min)
                    <input type="number" name="cooldown" inputmode="numeric" min="0" max="10080" value="{{ $current->cooldown ?? 0 }}" {{ $validation('cooldown') }}>
                    <small>Limit new alerts. Zero turns it off.</small>
                    @includeWhen(isset($issues['cooldown']), 'correlateops::rule-error', ['field' => 'cooldown'])
                </label>
                <label data-for="{{ $ordinary }}">Auto-resolve
                    <input type="number" name="recovery" data-recovery inputmode="numeric" min="0" max="10080" value="{{ $current->recovery ?? 0 }}" {{ $validation('recovery') }}>
                    <small>Minutes without a match. Zero turns it off.</small>
                    <noscript><small>For storage, capture failures and missing events, any positive value closes the alert on the first healthy check.</small></noscript>
                </label>
                <label data-for="missing capture storage" hidden>Auto-resolve
                    <select data-health-recovery disabled {{ $validation('recovery') }}>
                        <option value="0">Off</option>
                        <option value="1" @selected(($current->recovery ?? 0) > 0)>On first healthy check</option>
                    </select>
                    <small>Close the alert as soon as the check reports recovery.</small>
                </label>
            </div>
            @includeWhen(isset($issues['recovery']), 'correlateops::rule-error', ['field' => 'recovery'])
            <fieldset class="monitor-channels" @if(isset($issues['channels'])) tabindex="-1" {{ $validation('channels') }} @endif>
                <legend>Notify on opening</legend>
                @includeWhen(isset($issues['channels']), 'correlateops::rule-error', ['field' => 'channels'])
                @foreach(\CorrelateOps\LaravelPhp\Alerts\MonitorRule::CHANNELS as $channel => $label)
                    @php($hints = $channelHints[$channel] ?? [])
                    @php($warnings = $channel === 'email' ? $mailWarnings : [])
                    @php($selected = in_array($channel, $current->channels ?? [], true))
                    @php($hintId = 'setup-'.($rule->public_id ?? 'new').'-'.$channel)
                    <div class="channel-choice">
                        <label>
                            <input type="checkbox" name="channels[]" value="{{ $channel }}"
                                @if($hints || $warnings) aria-describedby="{{ $hintId }}" @endif
                                @if($hints && !$selected) disabled data-unavailable @endif
                                @checked($selected)>
                            {{ $label }}{{ $hints ? ' (unconfigured)' : '' }}
                        </label>
                        @if($hints || $warnings)
                            <small id="{{ $hintId }}">
                                @foreach($warnings as $warning)<span>{{ $warning }}</span>@endforeach
                                @foreach($hints as $variable => $action)
                                    <span>
                                        @if($action === 'Enable')
                                            Set <code>{{ $variable }}</code> to <code>true</code>.
                                        @elseif($channel === 'email')
                                            {{ $action }} <code>{{ $variable }}</code> for one recipient.
                                        @else
                                            {{ $action }} <code>{{ $variable }}</code>.
                                        @endif
                                    </span>
                                @endforeach
                            </small>
                        @endif
                    </div>
                @endforeach
            </fieldset>
            <small>Leave unchecked for dashboard only.@if($channelHints) Configure missing settings in the host’s <code>.env</code> or secret store. Refresh cached configuration if used.@endif</small>
            <div class="preview-actions">
                <label>Look back
                    <select name="hours">
                        @foreach([1 => '1 hour', 24 => '24 hours', 168 => '7 days'] as $value => $label)
                            <option value="{{ $value }}" @selected(($draft['hours'] ?? $initialPreview['hours'] ?? 24) === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <button class="action" name="action" value="preview" formnovalidate>Preview matches</button>
            </div>
            @if(isset($draft['matches']))
                <div class="rule-preview" role="status" tabindex="-1">
                    @if(in_array($monitor, ['capture','storage','missing']))
                        <strong>{{ $draft['matches'] }} {{ $monitor === 'missing' ? 'matching custom events' : 'stored health observations' }}</strong>
                        <p>Live health checks start after enabling. Past activity cannot confirm uninterrupted monitoring.</p>
                    @else
                        <strong>@include('correlateops::rule-counts', ['preview' => $draft])</strong>
                        <p>Before cooldown, across the selected period. No alerts were created.</p>
                    @endif
                    @if($draft['limited'])<p>Limited to the newest 1,000 events of this type.</p>@endif
                    @foreach($draft['samples'] as $sample)
                        <a href="{{ $link('events', ['event' => $sample['id']]) }}">{{ $clock->exact($sample['date']) }}</a>
                    @endforeach
                </div>
            @endif
        </div>
    @endif
    @if($rule?->enabled && $monitors)
        @php($restartId = 'restart-'.$rule->public_id)
        @php($limit = \CorrelateOps\LaravelPhp\Alerts\MonitorEvaluator::BATCH)
        <div class="rule-impact" @if(!$definition) data-for="{{ $all }}" @endif>
            <div id="{{ $restartId }}">
                @if($definition)
                    <strong>Changes restart evaluation</strong>
                    <p>Any change, even a rename, resets counts and cooldown. Saving without changes keeps both.</p>
                    @unless(in_array($definition->monitor, ['capture', 'storage']))
                        <p><strong>{{ $rule->pending > $limit ? $limit.'+' : $rule->pending }} {{ $rule->pending === 1 ? 'event' : 'events' }} waiting</strong> for the current monitor before filters. This count can change. A restart leaves these events unchecked.</p>
                    @endunless
                @else
                    <strong>Switching monitors starts a new evaluation</strong>
                @endif
                <p data-for="{{ $ordinary }} missing">An event monitor skips events already stored, including late arrivals with earlier IDs.</p>
                <p data-for="capture storage">Capture and storage monitors check current health.</p>
                <p>Open and acknowledged alerts from earlier evaluations need manual resolution.</p>
                <a href="{{ $historyUrl }}" target="_blank" rel="noopener" aria-label="Alert history, {{ number_format($rule->unresolved) }} unresolved across all versions, opens in a new tab">Alert history · {{ number_format($rule->unresolved) }} unresolved across all versions ↗</a>
            </div>
            <label>
                <input type="checkbox" name="confirm_restart" value="1"
                       aria-describedby="{{ $restartId }}{{ isset($issues['confirm_restart']) ? ' '.$errorPrefix.'confirm_restart' : '' }}"
                       @if(isset($issues['confirm_restart'])) aria-invalid="true" autofocus @endif>
                Restart evaluation if I save changes
            </label>
            @includeWhen(isset($issues['confirm_restart']), 'correlateops::rule-error', ['field' => 'confirm_restart'])
        </div>
    @endif
    <button class="action primary" name="action" value="save">{{ $rule ? 'Save changes' : 'Create rule' }}</button>
</form>
