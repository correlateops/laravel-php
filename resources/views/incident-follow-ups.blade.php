<section class="panel records incident-handoffs" aria-labelledby="handoffs-heading">
    <div class="panel-title"><h2 id="handoffs-heading">Recorded follow-ups</h2></div>
    @if(!$reviewsInstalled)
        <div class="empty">
            <h3>Incident reviews are unavailable</h3>
            <p>Install the optional <code>correlateops-review-migrations</code> migration to record handoffs at closure.</p>
        </div>
    @elseif(!$rows)
        <div class="empty">
            <h3>No recorded follow-ups</h3>
            <p>Work handed off when closing an incident will appear here. <a href="{{ $link('incidents', ['status' => 'resolved']) }}">Review resolved incidents</a></p>
        </div>
    @else
        <p>Open an incident to read its closure review. Each entry records a handoff. Check the tracking reference for current progress.</p>
        <ul>
            @foreach($rows as $item)
                <li>
                    <div>
                        <h3>
                            <a href="{{ $link('incidents', ['incidentId' => $item->public_id] + $range + ['view' => 'review'] + ($page > 1 ? ['from' => $page] : [])) }}">
                                {{ $item->title }} <span aria-hidden="true">→</span>
                            </a>
                        </h3>
                        <p>{{ $item->follow_up_summary }}</p>
                    </div>
                    <dl>
                        <div><dt>Handed to</dt><dd>{{ $item->recipient_email ?? 'Former admin' }}</dd></div>
                        <div><dt>Reference</dt><dd><code translate="no">{{ $item->reference ?? 'Unavailable' }}</code></dd></div>
                        <div>
                            <dt>Closed</dt>
                            <dd>@include('correlateops::closure-time', ['closedAt' => $item->closed_at])</dd>
                        </div>
                    </dl>
                </li>
            @endforeach
        </ul>
        @include('correlateops::pagination')
    @endif
</section>
