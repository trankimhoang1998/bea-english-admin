@php
    $canEdit = $storeUrl !== null;
    $bag = $errors->getBag('actionNote');
    $editingId = session('editing_note_id');
    $inputCls = 'w-full border border-outline-variant rounded-lg px-md py-sm text-body-sm text-on-surface bg-surface-container-lowest focus:border-primary focus:ring-1 focus:ring-primary/20 outline-none transition-all';
    $addFailed = $canEdit && $bag->any() && ! $editingId;
@endphp
<div id="actions" class="bg-surface-container-lowest border border-outline-variant rounded-xl shadow-sm overflow-hidden">
    <div class="flex items-center gap-sm px-lg py-md border-b border-outline-variant">
        <span class="material-symbols-outlined text-primary text-[20px]">task_alt</span>
        <h2 class="font-semibold text-headline-sm text-on-surface">Actions</h2>
    </div>

    @if ($canEdit)
        <form method="POST" action="{{ $storeUrl }}" class="px-lg py-md border-b border-outline-variant space-y-sm">
            @csrf
            <div class="grid grid-cols-1 md:grid-cols-4 gap-sm">
                <input type="date" name="action_date" required
                       value="{{ $addFailed ? old('action_date') : now('Asia/Ho_Chi_Minh')->toDateString() }}"
                       class="{{ $inputCls }}">
                <textarea name="content" rows="2" required placeholder="Action / note..."
                          class="{{ $inputCls }} md:col-span-2">{{ $addFailed ? old('content') : '' }}</textarea>
                <select name="status" class="{{ $inputCls }}">
                    @foreach (\App\Enums\ActionStatus::cases() as $st)
                        <option value="{{ $st->value }}" @selected(($addFailed ? old('status') : 'pending') === $st->value)>{{ $st->label() }}</option>
                    @endforeach
                </select>
            </div>
            @if ($addFailed)
                <ul class="text-label-sm text-error">
                    @foreach ($bag->all() as $message)
                        <li>{{ $message }}</li>
                    @endforeach
                </ul>
            @endif
            <button type="submit"
                    class="inline-flex items-center gap-xs bg-primary-container text-on-primary font-label-md px-md py-sm rounded-lg hover:brightness-110 transition-all active:scale-95">
                <span class="material-symbols-outlined text-[18px]">add</span>
                Add
            </button>
        </form>
    @endif

    @if ($notes->isEmpty())
        <p class="px-lg py-lg text-body-sm text-on-surface-variant">No actions yet.</p>
    @else
        <div class="overflow-x-auto">
            <table class="w-full text-left">
                <thead>
                    <tr class="border-b border-outline-variant text-label-sm text-on-surface-variant">
                        <th class="px-lg py-sm">Date</th>
                        <th class="px-lg py-sm">Content</th>
                        <th class="px-lg py-sm">Status</th>
                        @if ($canEdit)<th class="px-lg py-sm"></th>@endif
                    </tr>
                </thead>
                @foreach ($notes as $note)
                    @php
                        $reopen = $canEdit && (int) $editingId === $note->id;
                        $editDate = $reopen ? old('action_date') : $note->action_date->toDateString();
                        $editContent = $reopen ? old('content') : $note->content;
                        $editStatus = $reopen ? old('status') : $note->status->value;
                    @endphp
                    <tbody x-data="{ editing: {{ $reopen ? 'true' : 'false' }} }" class="border-b border-outline-variant text-body-sm text-on-surface align-top">
                        <tr x-show="!editing">
                            <td class="px-lg py-sm whitespace-nowrap">{{ $note->action_date->format('d/m/Y') }}</td>
                            <td class="px-lg py-sm">{!! nl2br(e($note->content)) !!}</td>
                            <td class="px-lg py-sm">@include('partials.action-status-badge', ['status' => $note->status])</td>
                            @if ($canEdit)
                                <td class="px-lg py-sm whitespace-nowrap">
                                    <button type="button" @click="editing = true"
                                            class="inline-flex items-center gap-xs text-label-sm text-primary hover:text-on-surface px-sm py-xs rounded-lg hover:bg-surface-container transition-colors">
                                        <span class="material-symbols-outlined text-[16px]">edit</span>
                                        Edit
                                    </button>
                                    <form id="del-note-{{ $note->id }}" method="POST" action="{{ route('manager.action-notes.destroy', $note) }}">
                                        @csrf @method('DELETE')
                                    </form>
                                    <button type="button"
                                            @click="$store.confirmModal.show('Delete this action?', 'del-note-{{ $note->id }}')"
                                            class="inline-flex items-center gap-xs text-label-sm text-error hover:text-on-surface px-sm py-xs rounded-lg hover:bg-error-container/30 transition-colors">
                                        <span class="material-symbols-outlined text-[16px]">delete</span>
                                        Delete
                                    </button>
                                </td>
                            @endif
                        </tr>
                        @if ($canEdit)
                            <tr x-show="editing" x-cloak>
                                <td colspan="4" class="px-lg py-sm">
                                    <form method="POST" action="{{ route('manager.action-notes.update', $note) }}" class="space-y-sm">
                                        @csrf @method('PUT')
                                        <div class="grid grid-cols-1 md:grid-cols-4 gap-sm">
                                            <input type="date" name="action_date" required value="{{ $editDate }}" class="{{ $inputCls }}">
                                            <textarea name="content" rows="2" required class="{{ $inputCls }} md:col-span-2">{{ $editContent }}</textarea>
                                            <select name="status" class="{{ $inputCls }}">
                                                @foreach (\App\Enums\ActionStatus::cases() as $st)
                                                    <option value="{{ $st->value }}" @selected($editStatus === $st->value)>{{ $st->label() }}</option>
                                                @endforeach
                                            </select>
                                        </div>
                                        @if ($reopen && $bag->any())
                                            <ul class="text-label-sm text-error">
                                                @foreach ($bag->all() as $message)
                                                    <li>{{ $message }}</li>
                                                @endforeach
                                            </ul>
                                        @endif
                                        <div class="flex items-center gap-sm">
                                            <button type="submit"
                                                    class="inline-flex items-center gap-xs bg-primary-container text-on-primary font-label-md px-md py-sm rounded-lg hover:brightness-110 transition-all active:scale-95">
                                                Save
                                            </button>
                                            <button type="button" @click="editing = false"
                                                    class="text-label-sm text-on-surface-variant hover:text-on-surface px-sm py-xs rounded-lg hover:bg-surface-container transition-colors">
                                                Cancel
                                            </button>
                                        </div>
                                    </form>
                                </td>
                            </tr>
                        @endif
                    </tbody>
                @endforeach
            </table>
        </div>
    @endif
</div>
