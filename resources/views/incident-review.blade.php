<section class="panel incident-review">
    @if($review)
        <h2>Closure review</h2>
        <small>
            Closed by {{ $review->reviewer_email ?? 'Former admin' }} ·
            @include('correlateops::closure-time', ['closedAt' => $review->closed_at])
        </small>
        <h3>Root cause</h3>
        <p>{{ $review->root_cause }}</p>
        <h3>Lessons learned</h3>
        <p>{{ $review->lessons }}</p>
        <h3>{{ $review->follow_up === 'handed_off' ? 'Follow-up handed off' : 'No follow-up required' }}</h3>
        <p>{{ $review->follow_up_summary }}</p>
        @if($review->follow_up_owner_id)
            <div class="handoff-record">Owner · {{ $review->recipient_email ?? 'Former admin' }}<br>Reference · <code>{{ $review->reference }}</code></div>
        @endif
        <h3>Why closure was safe</h3>
        <p>{{ $review->blocking_assessment }}</p>
    @elseif($incident->status === 'resolved')
        @php($draft = static fn ($key) => $incidentDraft['fields'][$key] ?? '')
        <h2>Review and close</h2>
        <small>Keep secrets and personal data out of the review. Each note can contain up to 500 characters.</small>
        @if($reviewError && empty($incidentDraft['field']))<p role="alert" class="notice" tabindex="-1" autofocus>{{ $reviewError }}</p>@endif
        <form class="rule-form" method="post" autocomplete="off" @if($reviewError) data-draft @endif action="{{ $change('close') }}">
            @csrf
            <input type="hidden" name="version" value="{{ $incidentDraft['version'] ?? $incident->version }}">
            <label>Root cause
                <textarea name="root_cause" {{ $incidentValidation('close', 'root_cause') }} maxlength="500" rows="3" required placeholder="What caused the incident? Include any uncertainty.">{{ $draft('root_cause') }}</textarea>
            </label>
            {{ $incidentError('close', 'root_cause') }}
            <label>Lessons learned
                <textarea name="lessons" {{ $incidentValidation('close', 'lessons') }} maxlength="500" rows="3" required placeholder="What should change next time?">{{ $draft('lessons') }}</textarea>
            </label>
            {{ $incidentError('close', 'lessons') }}
            <label>Follow-up actions
                <select name="follow_up" {{ $incidentValidation('close', 'follow_up') }} required>
                    <option value="">Choose a follow-up decision</option>
                    <option value="none_required" @selected($draft('follow_up') === 'none_required')>No further work required</option>
                    <option value="handed_off" @selected($draft('follow_up') === 'handed_off')>Handed off to a dashboard admin</option>
                </select>
            </label>
            {{ $incidentError('close', 'follow_up') }}
            <label>Follow-up summary
                <textarea name="follow_up_summary" {{ $incidentValidation('close', 'follow_up_summary') }} maxlength="500" rows="2" required placeholder="Describe the remaining work or explain why none is needed.">{{ $draft('follow_up_summary') }}</textarea>
            </label>
            {{ $incidentError('close', 'follow_up_summary') }}
            <fieldset class="handoff">
                <legend>For handed-off work only</legend>
                <label>Owner’s dashboard email
                    <input type="email" name="follow_up_owner" {{ $incidentValidation('close', 'follow_up_owner') }} maxlength="254" value="{{ $draft('follow_up_owner') }}">
                </label>
                {{ $incidentError('close', 'follow_up_owner') }}
                <label>Tracking reference
                    <input name="reference" {{ $incidentValidation('close', 'reference') }} maxlength="120" value="{{ $draft('reference') }}" placeholder="Ticket or work item ID">
                </label>
                {{ $incidentError('close', 'reference') }}
                <small>Arrange the handoff separately. This record won’t create a task or notify the owner.</small>
            </fieldset>
            <label>Blocking assessment · Why is it safe to close?
                <textarea name="blocking_assessment" {{ $incidentValidation('close', 'blocking_assessment') }} maxlength="500" rows="2" required placeholder="Explain why no remaining work blocks closure.">{{ $draft('blocking_assessment') }}</textarea>
            </label>
            {{ $incidentError('close', 'blocking_assessment') }}
            <small>You’ll be recorded as the reviewer. Closing is final and leaves the source Alert unchanged.</small>
            <button class="action primary">Close incident</button>
        </form>
    @else
        <h2>Review unavailable</h2>
    @endif
</section>
