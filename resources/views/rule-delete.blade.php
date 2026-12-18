@php($deleteIssue = $editing ? ($submitted['errors']['confirm_delete'] ?? null) : null)
<details class="delete-rule" @if($deleteIssue) open @endif>
    <summary>
        <span>Delete rule</span><span>Cancel deletion</span>
    </summary>
    <form method="post" action="{{ $link('rules.save', ['ruleId' => $item->public_id, 'page' => $page]) }}">
        @csrf
        <input type="hidden" name="version" value="{{ $editing ? $submitted['version'] : $item->version }}">
        <input type="hidden" name="action" value="delete">
        <h4>Delete “{{ $item->name }}”?</h4>
        <p>This permanently stops the rule. Existing alerts, incident evidence and queued notifications stay in place.</p>
        @if($item->unresolved)
            <p>{{ $item->unresolved }} unresolved {{ $item->unresolved === 1 ? 'alert' : 'alerts' }} will need manual resolution.</p>
        @endif
        @if($deleteIssue)<p role="alert" tabindex="-1" autofocus>{{ $deleteIssue }}</p>@endif
        <button class="action" name="confirm_delete" value="1">Confirm deletion</button>
    </form>
</details>
