@if(!$installed)
    <section class="panel empty">
        <h2>Set up local Incidents</h2>
        <p>Install Alerts first, then publish and run the <code>correlateops-incident-migrations</code> migration.</p>
    </section>
@elseif($incidentId !== null && !isset($incident))
    <section class="panel empty"><h2>Incident unavailable</h2><p>Return to <a href="{{ $link('incidents') }}">Incidents</a> to review retained records.</p></section>
@elseif($incidentId !== null)
    @include('correlateops::incident-detail')
@else
    <nav class="status-tabs" aria-label="Filter incidents">
        @foreach(['active', 'resolved', 'closed', 'cancelled', 'follow-ups'] as $value)
            @continue(!$reviewsInstalled && in_array($value, ['closed', 'follow-ups'], true))
            <a href="{{ $link('incidents', ['status' => $value]) }}" @if($status === $value) aria-current="page" @endif>{{ ucfirst($value) }}</a>
        @endforeach
    </nav>
    @if($status === 'follow-ups')
        @include('correlateops::incident-follow-ups')
    @else
        <section class="panel records">
            <div class="panel-title"><h2>{{ ucfirst($status) }} incidents</h2><a href="{{ $link('alerts') }}">View Alerts <svg aria-hidden="true"><use href="#arrow"/></svg></a></div>
            @if(!$rows)
                <div class="empty">
                    <svg aria-hidden="true"><use href="#incidents"/></svg>
                    <h3>No {{ $status }} incidents</h3>
                    <p>Open an unresolved <a href="{{ $link('alerts', ['status' => 'active']) }}">Alert</a> to declare an Incident.</p>
                </div>
            @else
                <div class="scroll" role="region" aria-label="Incidents" tabindex="0">
                    <table class="incident-list">
                        <thead><tr><th>Incident</th><th>Severity</th><th>Status</th><th>Owner</th><th>Updated</th></tr></thead>
                        <tbody>
                            @foreach($rows as $item)
                                <tr>
                                    <th scope="row"><a class="group-link" href="{{ $link('incidents', ['incidentId' => $item->public_id] + $range + ($page > 1 ? ['from' => $page] : [])) }}">{{ $item->title }}</a></th>
                                    <td><span class="severity {{ $item->severity }}">{{ ucfirst($item->severity) }}</span></td>
                                    <td>{{ ucfirst($item->status) }}</td>
                                    <td>{{ $item->owner_email ?? ($item->owner_id ? 'Former admin' : 'Unassigned') }}</td>
                                    <td>@include('correlateops::relative-time', ['instant' => $item->updated_at])</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @include('correlateops::pagination')
            @endif
        </section>
    @endif
@endif
