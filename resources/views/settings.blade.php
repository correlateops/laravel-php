@php
    $values = ($draft ?? []) + $preferences['values'];
    $defaults = $preferences['defaults'];
    $days = $preferences['values']['retention_days'];
    $field = $settingsProblem?->field;
    $groups = \CorrelateOps\LaravelPhp\EventCatalog::settings();
@endphp
<div class="preferences">
    @if($settingsProblem)
        <p class="notice" role="alert" id="settings-error" tabindex="-1" autofocus>
            {{ $settingsProblem->getMessage() }}
            @if($field)<a href="#{{ $field }}">Review field</a>@endif
        </p>
    @elseif(session('correlateops.settings'))
        <p class="notice" role="status">{{ session('correlateops.settings') }} Restart long-running processes to apply the changes.</p>
    @endif
    @unless($enabled)
        <p class="notice">Reporting is off. Set <code>CORRELATEOPS_ENABLED=true</code> in Laravel to activate these collectors.</p>
    @endunless
    <form method="post" action="{{ $link('settings.save') }}" id="monitoring-settings">
        @csrf
        <input type="hidden" name="version" value="{{ $preferences['version'] }}">
        <input type="hidden" name="action" value="save">
        <section class="panel">
            <div class="panel-title">
                <h2>Event capture</h2>
                @isset($sections['health'])
                    <a href="{{ $link('health') }}">Capture health →</a>
                @endisset
            </div>
            <p>Changes are saved in the monitoring database and apply to <strong>{{ $service }}</strong> in <strong>{{ $environment }}</strong> on the next application boot.
                @isset($sections['health'])
                    Compare revision <code translate="no">{{ $preferences['revision'] }}</code> in Capture health after restarting long-running processes.
                @else
                    Current revision <code translate="no">{{ $preferences['revision'] }}</code>. Run <code>php artisan correlateops:doctor</code> to check missing routes.
                @endisset
            </p>
            @if($dependencies['limited'])
                <p class="notice">Some rule dependencies could not be checked. Review enabled alert rules before changing capture. Settings checks up to 100 rules.</p>
            @endif
            @foreach($groups as $title => $rows)
                <div class="preference-heading">
                    <h3>{{ $title }}</h3>
                    @if($title === 'Performance')<span>Minimum duration</span>@elseif($title === 'Application logs')<span>Minimum level</span>@endif
                    <span>Capture</span>
                </div>
                @foreach($rows as $name => $hint)
                    @php
                        $key = 'capture_'.$name;
                        $uses = $dependencies['collectors'][$name] ?? [];
                        $label = \CorrelateOps\LaravelPhp\MonitoringSettings::COLLECTORS[$name];
                        $duration = \CorrelateOps\LaravelPhp\MonitoringSettings::DURATIONS[$name] ?? null;
                        $limit = $duration ?? ($name === 'logs' ? 'log_level' : null);
                    @endphp
                    <div class="preference-row">
                        <div>
                            <label for="{{ $key }}">{{ $label }}</label>
                            <small>{{ $hint }}</small>
                            @if($uses)
                                <small id="uses-{{ $name }}" class="collector-uses">
                                    @if(isset($sections['alert-rules']))<a href="{{ $link('alert-rules') }}">@endif{{ count($uses) }} enabled {{ count($uses) === 1 ? 'rule' : 'rules' }}@if(isset($sections['alert-rules']))</a>@endif
                                    · {{ implode(', ', array_slice($uses, 0, 3)) }}{{ count($uses) > 3 ? '…' : '' }}
                                    <strong role="status" @if($values[$key]) hidden @endif>With capture off, these rules lose new events.</strong>
                                </small>
                            @endif
                            @if(isset($preferences['overrides'][$key]) || isset($preferences['overrides'][$limit]))
                                <small class="custom-value">
                                    Default · {{ $defaults[$key] ? 'On' : 'Off' }}
                                    @if($duration) · {{ $defaults[$duration] ? $defaults[$duration].' ms' : 'Invalid' }}
                                    @elseif($name === 'logs') · {{ ucfirst($defaults['log_level'] ?? 'Invalid') }}@endif
                                </small>
                            @endif
                        </div>
                        @if($duration)
                            <label class="preference-limit">
                                <input type="number" inputmode="numeric" name="values[{{ $duration }}]" id="{{ $duration }}" data-current="{{ $preferences['values'][$duration] }}"
                                       aria-label="{{ $label }} minimum duration in milliseconds" min="1" step="1" required
                                       value="{{ $values[$duration] }}" @if($field === $duration) aria-invalid="true" aria-describedby="settings-error" @endif> ms
                            </label>
                        @elseif($name === 'logs')
                            <select name="values[log_level]" id="log_level" aria-label="Minimum log level" required data-current="{{ $preferences['values']['log_level'] }}"
                                    @if($field === 'log_level') aria-invalid="true" aria-describedby="settings-error" @endif>
                                @if(!$values['log_level'])<option value="">Select level</option>@endif
                                @foreach(\Monolog\Level::cases() as $level)
                                    <option value="{{ $level->toPsrLogLevel() }}" @selected($level->toPsrLogLevel() === $values['log_level'])>{{ $level->name }}</option>
                                @endforeach
                            </select>
                        @endif
                        <input type="hidden" name="values[{{ $key }}]" value="0">
                        <input class="capture-switch" type="checkbox" role="switch" id="{{ $key }}" name="values[{{ $key }}]" value="1" data-current="{{ (int) $preferences['values'][$key] }}"
                               @checked($values[$key]) @if($uses) aria-describedby="uses-{{ $name }}" @endif>
                        @if($name === 'slow_queries' || $name === 'exceptions')
                            @php
                                $querySources = $name === 'slow_queries';
                                $option = $querySources ? 'capture_query_sources' : 'capture_failure_details';
                                $helpId = $querySources ? 'query-source-hint' : 'failure-details-hint';
                            @endphp
                            <div class="capture-detail">
                                <input type="hidden" name="values[{{ $option }}]" value="0">
                                <label for="{{ $option }}">
                                    <input type="checkbox" id="{{ $option }}" name="values[{{ $option }}]" value="1"
                                           data-current="{{ (int) $preferences['values'][$option] }}" @checked($values[$option])
                                           aria-describedby="{{ $helpId }}{{ $field === $option ? ' settings-error' : '' }}"
                                           @if($field === $option) aria-invalid="true" @endif>
                                    {{ $querySources ? 'Record query sources' : 'Record failure details' }}
                                </label>
                                @if($querySources)
                                    <small id="{{ $helpId }}">Adds the application filename and line to new slow queries when capture is on. Filenames can reveal internal details.</small>
                                @else
                                    <small id="{{ $helpId }}">Adds application file locations to new exceptions and failed jobs, plus Artisan command names for console exceptions. Names can reveal internal details. Arguments and messages stay private.</small>
                                @endif
                                @if(isset($preferences['overrides'][$option]))
                                    <small class="custom-value">Default · {{ $defaults[$option] ? 'On' : 'Off' }}</small>
                                @endif
                            </div>
                        @endif
                    </div>
                @endforeach
            @endforeach
        </section>
        <section class="panel">
            <div class="panel-title">
                <h2>Event storage</h2>
                @isset($sections['health'])
                    <a href="{{ $link('health', ['queue' => 1]) }}#event-queue">Inspect event queue →</a>
                @endisset
            </div>
            <div class="retention-row">
                <div>
                    <label for="event_processing">Write events</label>
                    <small id="processing-hint">Synchronous writes happen immediately. Queued events appear after the worker stores them.</small>
                </div>
                <select id="event_processing" name="values[event_processing]" required data-current="{{ $preferences['values']['event_processing'] }}"
                        aria-describedby="processing-hint worker-setup{{ $field === 'event_processing' ? ' settings-error' : '' }}"
                        @if($field === 'event_processing') aria-invalid="true" @endif>
                    @if(!$values['event_processing'])<option value="">Select mode</option>@endif
                    <option value="sync" @selected($values['event_processing'] === 'sync')>Synchronous</option>
                    <option value="queue" @selected($values['event_processing'] === 'queue')>Queued</option>
                </select>
            </div>
            <p id="worker-setup">For queued storage, use Laravel’s default database or Redis queue connection and keep a dedicated worker running.</p>
            <code class="worker-command">php artisan queue:work <span>--queue=correlateops</span></code>
            <p>After switching to synchronous writes, restart producers and inspect the queue. Let pending jobs finish before stopping workers or changing keys.</p>
        </section>
        <section class="panel">
            <h2>Event retention</h2>
            <div class="retention-row">
                <div>
                    <label for="retention_days">Keep events for</label>
                    <small>Saving does not delete data. Rule windows, active alerts and incidents can keep related events beyond this period.</small>
                    @if(isset($preferences['overrides']['retention_days']))
                        <small class="custom-value">Default · {{ $defaults['retention_days'] ?? 'Invalid' }} days</small>
                    @endif
                </div>
                <label class="preference-limit">
                    <input type="number" inputmode="numeric" name="values[retention_days]" id="retention_days" min="1" max="3650" required
                           data-current="{{ $days }}" value="{{ $values['retention_days'] }}" @if($field === 'retention_days') aria-invalid="true" aria-describedby="settings-error" @endif> days
                </label>
            </div>
            <button type="submit" class="action preview-retention" name="preview" value="1" formnovalidate>Preview pruning</button>
            @isset($preview)
                <p class="notice" role="status" id="retention-preview" tabindex="-1" autofocus>
                    <strong>Next prune ·
                        @if($preview['limited'] && !$preview['eligible'])
                            Scan incomplete
                        @else
                            {{ $preview['limited'] ? 'At least ' : '' }}{{ number_format($preview['eligible']) }} {{ $preview['eligible'] === 1 ? 'event' : 'events' }} eligible
                        @endif
                    </strong>
                    at {{ $values['retention_days'] }} {{ $values['retention_days'] === 1 ? 'day' : 'days' }} of retention.
                    @if($preview['limited'])
                        Only part of the history was checked. Previews leave the scan position unchanged.
                        @if($preview['needs_upgrade'] ?? false)
                            Upgrade local storage to save progress between runs.
                        @endif
                    @endif
                    The estimate excludes protected evidence. A run removes up to 5,000 events. No changes saved.
                </p>
            @endisset
            <div class="retention-row auto-prune">
                <div>
                    <label for="schedule_pruning">Prune expired events hourly</label>
                    <small id="prune-hint">Requires a running Laravel scheduler. An existing host pruning schedule takes precedence and runs independently of this switch.</small>
                </div>
                <input type="hidden" name="values[schedule_pruning]" value="0">
                <input class="capture-switch" type="checkbox" role="switch" id="schedule_pruning" name="values[schedule_pruning]" value="1"
                       aria-describedby="prune-hint" data-current="{{ (int) $preferences['values']['schedule_pruning'] }}" @checked($values['schedule_pruning'])>
            </div>
            <label class="confirm-change notice" id="confirm-retention">
                <input type="checkbox" name="confirm" value="1">
                I understand that enabling hourly pruning or {{ $days ? 'reducing retention from '.$days.($days === 1 ? ' day' : ' days') : 'repairing invalid retention' }} can permanently remove older events on the next run.
            </label>
        </section>
        <div class="save-preferences">
            <span aria-live="polite">
                @if($preferences['saved'])
                    Updated @include('correlateops::relative-time', ['instant' => $preferences['updated']])
                @else
                    Using package defaults
                @endif
            </span>
            <button type="submit" class="action primary">Save changes</button>
        </div>
    </form>
    <details id="recent-changes">
        <summary>Recent changes</summary>
        <p>Up to 20 changes and conflicts in this scope over the last seven days. A busy, cleared or local cache can leave gaps. Admin accounts apply to the whole dashboard.</p>
        @if($changes === null)
            <p>History is unavailable. Check Laravel’s cache. You can still manage settings and accounts.</p>
        @elseif(! $changes)
            <p>No recent changes recorded.</p>
        @else
            <ol class="incident-timeline">
                @foreach($changes as $change)
                    <li>
                        <div class="rule-header">
                            <strong>{{ \CorrelateOps\LaravelPhp\Dashboard\RecentChanges::ACTIONS[$change['action']] }} · {{ $change['saved'] ? 'Saved' : 'Conflict' }}</strong>
                            @include('correlateops::relative-time', ['instant' => $change['time']])
                        </div>
                        <small>
                            {{ $change['actor'] === null ? 'CLI' : 'Admin #'.$change['actor'] }}
                            @if(is_string($change['target']))
                                · Rule <code>{{ $change['target'] }}</code>
                            @elseif(is_int($change['target']))
                                · Account #{{ $change['target'] }}
                            @else
                                · Current service and environment
                            @endif
                        </small>
                    </li>
                @endforeach
            </ol>
        @endif
    </details>
    @if($preferences['saved'])
        <details id="reset" @if($field === 'reset') open @endif>
            <summary>Restore defaults</summary>
            <form method="post" action="{{ $link('settings.save') }}">
                @csrf
                <input type="hidden" name="action" value="reset">
                <input type="hidden" name="version" value="{{ $preferences['version'] }}">
                <label class="confirm-change notice">
                    <input type="checkbox" name="confirm" value="1" required>
                    Restore package defaults for this service and environment, use synchronous writes, turn off package pruning and use retention of {{ $defaults['retention_days'] ?? 'an invalid number of' }} days. Shorter retention can permanently remove older events on the next prune.
                </label>
                <button class="action" type="submit">Restore defaults</button>
            </form>
        </details>
    @endif
</div>
