@if(!$installed)
    <section class="panel empty">
        <h2>Set up local Alerts</h2>
        <p>Install Signals first, then publish and run the <code>correlateops-alert-migrations</code> migration.</p>
    </section>
@elseif($section === 'alert-rules' && (!isset($sections['alert-rules']) || (isset($firstAlertExample) && !$canRespond)))
    <p class="notice">Alert routes are unavailable. Rebuild the route cache and run <code>php artisan correlateops:doctor</code>.</p>
@elseif(!empty($reportNeedsMonitors))
    <section class="panel empty" id="new-rule">
        <h2>Set up monitor rules</h2>
        <p>Run <code>php artisan correlateops:install --plan</code> to check which monitor migrations are missing.</p>
    </section>
@elseif(!empty($missingReport))
    <section class="panel empty" id="new-rule">
        <h2>Report unavailable</h2>
        <p>The filter is invalid or the event is no longer available in this period. Reopen the report and choose a current result.</p>
        <nav class="report-links" aria-label="Monitoring reports">
            @foreach(['slow-requests', 'slow-queries', 'outgoing-http', 'jobs'] as $screen)
                @if(isset($sections[$screen]))<a class="button" href="{{ $link($screen) }}">{{ $sections[$screen] }}</a>@endif
            @endforeach
        </nav>
    </section>
@elseif(isset($firstAlertExample) && (!$firstAlertExample || !$enabled || $settingsUnavailable))
    <section class="panel empty">
        <h2>Example unavailable</h2>
        <p>Check local capture and monitor storage before creating the example.</p>
        <a href="{{ $link('overview', ['setup' => 1]) }}#setup">Review setup checklist</a>
    </section>
@elseif($section === 'alert-rules')
    @include('correlateops::rules')
@elseif(!empty($missingRule))
    <section class="panel empty">
        <h2>Rule unavailable</h2>
        <p><a href="{{ $link('alerts', ['status' => 'active']) }}">View all unresolved alerts</a></p>
    </section>
@elseif($alertId !== null)
    @isset($alert)
        @include('correlateops::alert-detail')
    @else
        <section class="panel empty"><h2>Alert unavailable</h2><p>Return to <a href="{{ $link('alerts') }}">Alerts</a> to review retained records.</p></section>
    @endisset
@else
    @isset($filterRule)
        <p class="history-filter">
            <span>Rule · <strong>{{ $filterRule->name }}</strong></span>
            <a href="{{ $link('alerts', ['status' => $status]) }}">Clear rule filter</a>
        </p>
    @endisset
    <nav class="status-tabs" aria-label="Filter alerts">
        @foreach(['active' => 'Unresolved', 'open' => 'Open', 'acknowledged' => 'Acknowledged', 'resolved' => 'Resolved', 'all' => 'All'] as $value => $label)
            <a href="{{ $link('alerts', ['status' => $value] + $ruleFilter) }}" @if($status === $value) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav>
    <section class="panel records">
        <div class="panel-title">
            <h2>Rule matches</h2>
            @isset($sections['alert-rules'])
                <a href="{{ $link('alert-rules') }}">Manage rules <svg aria-hidden="true"><use href="#arrow"/></svg></a>
            @endisset
        </div>
        @if(!$rows)
            <div class="empty">
                <svg aria-hidden="true"><use href="#alerts"/></svg>
                <h3>{{ $status === 'all' ? 'No alerts yet' : 'No '.($status === 'active' ? 'unresolved' : $status).' alerts' }}</h3>
                <p>Enabled rules evaluate stored events and Signals when <code>correlateops:signals</code> runs.</p>
            </div>
        @else
            <div class="scroll" role="region" aria-label="Alerts" tabindex="0">
                <table class="alerts">
                    <thead><tr><th>Rule and source</th><th>Severity</th><th>Status</th><th>Occurrences</th><th>Last seen</th></tr></thead>
                    <tbody>
                        @foreach($rows as $row)
                            @php($item = $row['alert'])
                            <tr>
                                <th scope="row">
                                    <a class="group-link" href="{{ $link('alerts', ['alertId' => $item->public_id] + $range + ($page > 1 ? ['from' => $page] : [])) }}">{{ $item->rule_name }}
                                        <small>{{ $row['class'] ?? 'Unknown exception' }} {{ $row['route'] ?? '' }}</small>
                                    </a>
                                </th>
                                <td><span class="severity {{ $item->severity }}">{{ ucfirst($item->severity) }}</span></td>
                                <td>{{ ucfirst($item->status) }}</td>
                                <td>{{ number_format($item->signal_count) }}<span class="mobile-label"> {{ $item->signal_count == 1 ? 'occurrence' : 'occurrences' }}</span></td>
                                <td>@include('correlateops::relative-time', ['instant' => $item->last_seen])</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @include('correlateops::pagination')
        @endif
    </section>
@endif
