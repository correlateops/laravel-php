@php
    $labels = [
        'declare' => 'Incident declared', 'claim' => 'Took ownership', 'release' => 'Released ownership',
        'acknowledge' => 'Incident acknowledged', 'investigate' => 'Investigation started',
        'mitigate' => 'Mitigation started', 'monitor' => 'Monitoring started', 'note' => 'Added a note',
        'resolve' => 'Incident resolved', 'cancel' => 'Incident cancelled', 'close' => 'Incident closed',
    ];
    $mine = (int) $incident->owner_id === auth('correlateops')->id();
    $detail = ['incidentId' => $incidentId] + $range + ($returnPage > 1 ? ['from' => $returnPage] : []);
    $change = static fn ($action) => $link('incident.change', ['action' => $action] + $detail);
    $hasReview = $reviewsInstalled && in_array($incident->status, ['resolved', 'closed'], true);
@endphp
<section class="panel incident-summary">
    <div class="rule-header">
        <h2><span class="severity {{ $incident->severity }}">{{ ucfirst($incident->severity) }}</span> {{ ucfirst($incident->status) }}</h2>
        <div class="rule-header">
            <span>Owner · {{ $incident->owner_email ?? ($incident->owner_id ? 'Former admin' : 'Unassigned') }}</span>
            @if(!$incident->finished_at && !$mine)
                <form method="post" action="{{ $change('claim') }}">
                    @csrf
                    <input type="hidden" name="version" value="{{ $incident->version }}">
                    <button class="action">{{ $incident->owner_id ? 'Take over' : 'Assign to me' }}</button>
                </form>
            @endif
        </div>
    </div>
    <p>{{ $incident->summary }}</p>
    <a href="{{ $link('alerts', ['alertId' => $source->public_id]) }}">Source Alert · {{ $source->rule_name }} ({{ ucfirst($source->status) }})</a>
</section>
<nav class="status-tabs incident-tabs" aria-label="Incident details">
    <a href="{{ $link('incidents', $detail) }}" @if(!$evidence && !$reviewTab) aria-current="page" @endif>Timeline</a>
    <a href="{{ $link('incidents', $detail + ['view' => 'evidence']) }}" @if($evidence) aria-current="page" @endif>Evidence ({{ $incident->signal_count }})</a>
    @if($hasReview)
        <a href="{{ $link('incidents', $detail + ['view' => 'review']) }}" @if($reviewTab) aria-current="page" @endif>Review</a>
    @endif
</nav>
@if($evidence)
    @include('correlateops::history')
@else
    <div class="rule-layout">
        @if($reviewTab)
            @include('correlateops::incident-review')
        @else
        <section class="panel records">
            <div class="panel-title"><h2>Response timeline</h2><span>Newest first · {{ $clock->timezone }}</span></div>
            <ol class="incident-timeline">
                @forelse($rows as $entry)
                    <li>
                        <div class="rule-header">
                            <strong>{{ $labels[$entry->action] }}</strong>
                            @include('correlateops::recorded-time', ['instant' => $entry->recorded_at])
                        </div>
                        <small>{{ $entry->actor_email ?? 'Former admin' }}</small>
                        @if($entry->note !== null)<p>{{ $entry->note }}</p>@endif
                    </li>
                @empty
                    <li>No timeline entries are available for this incident.</li>
                @endforelse
            </ol>
            @include('correlateops::pagination')
        </section>
        @endif
        @if(!$incident->finished_at)
            @include('correlateops::incident-response')
        @elseif(in_array($incident->status, ['resolved', 'closed'], true))
            <section class="panel recovery">
                <h2>Recovery assessment</h2>
                <p>{{ $incident->assessment }}</p>
                <strong>{{ ucfirst(str_replace('_', ' ', $incident->recovery_kind)) }}</strong>
                <small>@include('correlateops::recorded-time', ['instant' => $incident->recovery_occurred_at]) · {{ $incident->recovery_release ?? 'No release' }}</small>
                @if($incident->recovery_event_id)
                    <a href="{{ $eventLink($incident->recovery_event_public_id) }}"><code>{{ $incident->recovery_event_public_id }}</code></a>
                @else
                    <code>{{ $incident->recovery_event_public_id }}</code>
                @endif
                @if($hasReview && !$reviewTab)
                    <a class="review-link" href="{{ $link('incidents', $detail + ['view' => 'review']) }}">{{ $review ? 'View closure review' : 'Review and close' }} →</a>
                @elseif(!$reviewsInstalled)
                    <small>Install the optional review migration to close resolved Incidents.</small>
                @endif
            </section>
        @else
            <section class="panel"><h2>Incident cancelled</h2><p>The source Alert can still be managed separately.</p></section>
        @endif
    </div>
@endif
