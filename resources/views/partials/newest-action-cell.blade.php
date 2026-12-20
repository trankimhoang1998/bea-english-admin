@if($note)
    <div class="flex flex-col items-start gap-xs">
        <span class="text-body-sm text-secondary">{{ $note->action_date->format('d/m/Y') }}</span>
        @include('partials.action-status-badge', ['status' => $note->status])
    </div>
@else
    <span class="text-body-sm text-secondary">—</span>
@endif
