@php
    $channelHints = \CorrelateOps\LaravelPhp\Notifications\ChannelDestination::setupHints(config());
    $mailWarnings = isset($channelHints['email']) ? [] : \CorrelateOps\LaravelPhp\Notifications\ChannelDestination::emailWarnings(config());
    $captureHints = \CorrelateOps\LaravelPhp\Dashboard\RuleCapture::hints($capture, $settingsUnavailable);
    $monitorLabels = \CorrelateOps\LaravelPhp\Alerts\MonitorRule::LABELS;
    $submitted = request()->attributes->get('ruleDraft');
    $exampleFields = \CorrelateOps\LaravelPhp\Dashboard\FirstAlert::EXAMPLE;
    $showExample = $monitors && ($firstAlertExample ?? false) && !$submitted;
@endphp
<div class="rule-layout monitor-layout">
    <section class="panel records">
        <div class="panel-title"><h2>Monitoring rules</h2><a href="#new-rule">New rule <svg aria-hidden="true"><use href="#arrow"/></svg></a></div>
        @include('correlateops::schedule-status', ['compact' => true])
        @if(session('correlateops.rule_deleted'))
            <p class="notice" role="status">Rule deleted. Existing alerts are still available.</p>
        @endif
        @forelse($rows as $item)
            @php
                $definition = $item->monitor;
                $unavailable = !$definition && $item->minimum === 'event';
                $editing = $submitted && $submitted['id'] === $item->public_id;
                $resultMessage = session('correlateops.rule_result.'.$item->public_id);
                $historyUrl = $link('alerts', ['rule' => $item->public_id, 'status' => 'all']);
            @endphp
            <article class="rule" id="rule-{{ $item->public_id }}" tabindex="-1">
                @if($resultMessage)<p class="rule-result" role="status">{{ $resultMessage }}</p>@endif
                <div class="rule-header">
                    <div>
                        <h3>{{ $item->name }} <span class="version">{{ $item->enabled ? 'Enabled' : 'Disabled' }}</span></h3>
                        <p>
                            @if($unavailable)
                                Monitor settings unavailable
                            @elseif($definition)
                                {{ $monitorLabels[$definition->monitor] }} ·
                                @if(in_array($definition->monitor, ['storage', 'capture']))
                                    Health check
                                @elseif($definition->monitor === 'missing')
                                    No event for {{ $definition->minutes }} min
                                @else
                                    {{ $definition->threshold }} in {{ $definition->minutes }} min
                                @endif
                            @else
                                {{ $item->minimum === 'high' ? 'High' : 'Medium or High' }} Signal
                            @endif
                            → <span class="severity {{ $item->severity }}">{{ ucfirst($item->severity) }}</span>
                        </p>
                    </div>
                    @if(!$unavailable || $item->enabled)
                        <form method="post" action="{{ $link('rules.save', ['ruleId' => $item->public_id, 'page' => $page]) }}">
                            @csrf
                            <input type="hidden" name="version" value="{{ $item->version }}">
                            <button class="action {{ $item->enabled ? '' : 'primary' }}" name="action" value="{{ $item->enabled ? 'disable' : 'enable' }}" aria-label="{{ $item->enabled ? 'Disable' : 'Enable' }} {{ $item->name }}"
                                    @if($item->minimum === 'event') aria-describedby="toggle-{{ $item->public_id }}" @endif>
                                {{ $item->enabled ? 'Disable' : 'Enable' }}
                            </button>
                        </form>
                    @endif
                </div>
                @if($item->minimum === 'event')
                    <small id="toggle-{{ $item->public_id }}">
                        @if($item->enabled) Disabling stops checks and automatic resolution. @endif
                        {{ $item->enabled ? 'Re-enabling' : 'Enabling' }} starts a new evaluation.
                        @if($definition && !in_array($definition->monitor, ['capture', 'storage'])) Events already stored are skipped. @endif
                    </small>
                @endif
                @if($definition)
                    @if($definition->description)<p>{{ $definition->description }}</p>@endif
                    <div class="rule-facts">
                        @foreach($definition->conditions as $key => $value)
                            <code>{{ $key === 'duration' ? '> '.$value.' ms' : $value }}</code>
                        @endforeach
                    </div>
                    <p class="monitor-caption">
                        {{ $definition->channels ? implode(' · ', array_map(fn ($key) => \CorrelateOps\LaravelPhp\Alerts\MonitorRule::CHANNELS[$key], $definition->channels)) : 'Dashboard only' }}
                        @if($item->enabled && $item->checked_at)
                            · Checked @include('correlateops::relative-time', ['instant' => intdiv((int) $item->checked_at, 1000000)])
                        @elseif($item->enabled)
                            · Awaiting first check
                        @endif
                    </p>
                    @if($item->enabled)
                        @include('correlateops::rule-status')
                    @endif
                    @isset($item->firstAlertStep)
                        @if($item->firstAlertStep === 'verify')
                            <p>Open Alert history and compare the Event ID with your receipt. Resolve the test alert when you finish.</p>
                        @elseif($item->firstAlertStep === 'cleanup')
                            <p>After checking the resolved alert in Alert history, disable or delete the example rule.</p>
                        @elseif($item->firstAlertStep === 'detect')
                            <p>Custom events are waiting. Run <code>php artisan correlateops:signals</code> and check the event link on your receipt.</p>
                        @elseif($item->firstAlertStep === 'record' && $enabled)
                            <p>In an isolated demo, run <code>php artisan correlateops:test --event</code> now. This writes a real event and can match other rules.</p>
                        @elseif($item->firstAlertStep === 'enable')
                            <p>Enable this rule before recording a new test event. Previously stored events are for preview only.</p>
                        @endif
                        <a href="{{ $link('overview', ['setup' => 1]) }}#setup">Review the first alert steps</a>
                    @endisset
                @endif
                @php($captureHint = $captureHints[$definition->monitor ?? 'signal'] ?? null)
                @if($unavailable)
                    <p class="notice">Evaluation paused. Check the installed package version and monitor tables, then restore this rule’s saved settings. Existing alerts are still available.</p>
                @elseif($item->enabled && $captureHint?->warns($definition->conditions ?? []))
                    <p class="capture-gap">
                        {{ $captureHint->message }}
                        @if($captureHint->field && isset($sections['settings']))
                            <a href="{{ $link('settings') }}#{{ $captureHint->field }}">Edit capture settings</a>
                        @endif
                    </p>
                @endif
                <a class="rule-history" href="{{ $historyUrl }}" aria-label="Alert history for {{ $item->name }}, {{ number_format($item->unresolved) }} unresolved across all versions">
                    Alert history <span>{{ number_format($item->unresolved) }} unresolved across all versions</span><svg aria-hidden="true"><use href="#arrow"/></svg>
                </a>
                @if($unavailable)
                    @include('correlateops::rule-delete')
                @else
                    <details @if($editing) open @endif>
                        <summary>Edit rule <svg aria-hidden="true"><use href="#down"/></svg></summary>
                        @include('correlateops::rule-form', ['rule' => $item, 'definition' => $definition, 'draft' => $editing ? $submitted : null])
                        @include('correlateops::rule-delete')
                    </details>
                @endif
            </article>
        @empty
            <div class="empty">
                <svg aria-hidden="true"><use href="#alert-rules"/></svg>
                <h3>No rules yet</h3>
                <p>{{ $monitors ? 'Choose a monitor and preview recent matches.' : 'Choose a repeated exception threshold.' }} Enable the rule when you’re ready.</p>
                @if($monitors && !$showExample)
                    <a href="{{ $link('overview', ['setup' => 1]) }}#setup">Verify your first alert</a>
                @endif
            </div>
        @endforelse
        @include('correlateops::pagination')
    </section>
    <section class="panel" id="new-rule" tabindex="-1">
        <h2>New rule</h2>
        @if($showExample)
            <p class="notice">Dashboard-only example. Leave all notification channels unchecked. Select <strong>Create rule</strong>, then <strong>Enable</strong> before sending a fresh test event.</p>
        @endif
        @unless($monitors)
            <p>Install <code>correlateops-monitor-migrations</code> to use event and health rules.</p>
        @endunless
        @include('correlateops::rule-form', [
            'rule' => null, 'definition' => $showExample ? \CorrelateOps\LaravelPhp\Alerts\MonitorRule::from($exampleFields) : ($reportPreview['definition'] ?? null),
            'initialPreview' => $reportPreview ?? null,
            'initialName' => $showExample ? $exampleFields['name'] : '',
            'draft' => ($submitted['id'] ?? null) === null ? $submitted : null,
        ])
        <small>New rules start disabled. Enable a rule to monitor future activity.</small>
    </section>
</div>
