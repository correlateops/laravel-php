@php
    $next = \CorrelateOps\LaravelPhp\Incidents\IncidentManager::NEXT[$incident->status];
    $draftAction = $incidentDraft['action'] ?? null;
    $draft = $draftAction === $next ? $incidentDraft['fields'] : [];
    $early = in_array($next, ['investigate', 'mitigate'], true);
    $buttons = ['investigate' => 'Start investigation', 'mitigate' => 'Start mitigation', 'monitor' => 'Start monitoring', 'resolve' => 'Resolve incident'];
    $prompts = ['mitigate' => 'What are you doing to reduce impact?', 'monitor' => 'What changed after mitigation?', 'resolve' => 'Resolution summary'];
@endphp
<section class="panel incident-response">
    <h2>Response</h2>
    <small>Keep secrets and personal data out of notes.</small>
    <form class="rule-form" method="post" autocomplete="off" @if($draft) data-draft @endif action="{{ $change($next) }}">
        @csrf
        @if($draft && empty($incidentDraft['field']))<p role="alert" class="notice" tabindex="-1" autofocus>{{ $incidentDraft['message'] }}</p>@endif
        <input type="hidden" name="version" value="{{ $draft ? $incidentDraft['version'] : $incident->version }}">
        @if(isset($prompts[$next]))
            <label>{{ $prompts[$next] }}<textarea name="note" {{ $incidentValidation($next, 'note') }} maxlength="500" rows="3" required>{{ $draft['note'] ?? '' }}</textarea></label>
            {{ $incidentError($next, 'note') }}
        @endif
        @if($next === 'resolve')
            <label>How did you verify recovery?<textarea name="assessment" {{ $incidentValidation($next, 'assessment') }} maxlength="500" rows="3" required>{{ $draft['assessment'] ?? '' }}</textarea></label>
            {{ $incidentError($next, 'assessment') }}
            <label>Supporting Event ID
                <input name="event_id" {{ $incidentValidation($next, 'event_id', 'recovery-help') }} list="recovery-events" required pattern="[a-f0-9]{32}" value="{{ $draft['event_id'] ?? '' }}" placeholder="Select or paste an Event ID">
            </label>
            {{ $incidentError($next, 'event_id') }}
            <datalist id="recovery-events">
                @foreach($recent as $event)
                    <option value="{{ $event->event_id }}">{{ $event->kind }} · {{ $clock->exact($event->occurred_at) }} · {{ $event->release }}</option>
                @endforeach
            </datalist>
            <small id="recovery-help">Choose a recent Event or paste an ID from <a href="{{ $link('events') }}" target="_blank" rel="noopener">Events</a>. The Event needs a valid time at or before now. Resolving this Incident leaves the Alert unchanged.</small>
        @endif
        <button class="action primary">{{ $buttons[$next] }}</button>
    </form>
    @if($early && !$incident->acknowledged_at)
        <form class="rule-form" method="post" action="{{ $change('acknowledge') }}">
            @csrf
            <input type="hidden" name="version" value="{{ $incident->version }}">
            <button class="action">Acknowledge incident</button>
        </form>
    @endif
    @foreach(['note' => 'Add note', 'release' => 'Release ownership', 'cancel' => 'Cancel incident'] as $action => $label)
        @continue(($action === 'release' && !$mine) || ($action === 'cancel' && !$early))
        @php($retry = $draftAction === $action)
        <details class="match-log" @if($retry) open @endif>
            <summary>{{ $label }} <svg aria-hidden="true"><use href="#down"/></svg></summary>
            <form class="rule-form" method="post" autocomplete="off" @if($retry) data-draft @endif action="{{ $change($action) }}">
                @csrf
                @if($retry && empty($incidentDraft['field']))<p role="alert" class="notice" tabindex="-1" autofocus>{{ $incidentDraft['message'] }}</p>@endif
                <input type="hidden" name="version" value="{{ $retry ? $incidentDraft['version'] : $incident->version }}">
                <label>{{ $action === 'note' ? 'Investigation note' : 'Reason' }}<textarea name="note" {{ $incidentValidation($action, 'note') }} rows="3" required maxlength="500">{{ $retry ? $incidentDraft['fields']['note'] : '' }}</textarea></label>
                {{ $incidentError($action, 'note') }}
                <button class="action">{{ $label }}</button>
            </form>
        </details>
    @endforeach
</section>
