<select name="status"
        class="border border-outline-variant rounded-lg px-md py-sm text-body-sm text-on-surface bg-surface-container-lowest focus:border-primary focus:ring-1 focus:ring-primary/20 outline-none transition-all shrink-0 w-48">
    <option value="">All statuses</option>
    @foreach(\App\Enums\ActionStatus::cases() as $case)
        <option value="{{ $case->value }}" @selected(request('status') === $case->value)>{{ $case->label() }}</option>
    @endforeach
    <option value="none" @selected(request('status') === 'none')>No actions</option>
</select>
