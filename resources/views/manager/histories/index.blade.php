<x-app-layout>
    <x-slot name="title">Teaching Histories | BEA English</x-slot>
    <x-slot name="header">
        <div>
            <h1 class="font-bold text-headline-sm text-on-surface">Teaching Histories</h1>
            <p class="text-label-sm text-secondary mt-xs">View and manage all lesson records</p>
        </div>
    </x-slot>

    {{-- Filters --}}
    @php
        $selTeacher = $teachers->firstWhere('id', request('teacher_id'));
        $selStudent = $students->firstWhere('id', request('student_id'));
        $teacherInitSearch = $selTeacher ? $selTeacher->user->name . ' (' . $selTeacher->teacher_id . ')' : '';
        $studentInitSearch = $selStudent ? $selStudent->user->name . ' (' . $selStudent->student_id . ')' : '';
    @endphp

    <script>
        window._historyFilters = {
            teacherOptions: @json($teachers->map(fn($t) => ['id' => $t->id, 'name' => $t->user->name, 'code' => $t->teacher_id])),
            studentOptions: @json($students->map(fn($s) => ['id' => $s->id, 'name' => $s->user->name, 'code' => $s->student_id])),
            teacherInit: @json($teacherInitSearch),
            studentInit: @json($studentInitSearch),
            teacherValue: @json(request('teacher_id', '')),
            studentValue: @json(request('student_id', '')),
        };
    </script>

    <form method="GET" action="{{ route('manager.histories.index') }}"
          class="bg-surface-container-lowest border border-outline-variant rounded-xl shadow-sm p-md mb-md space-y-md">

        {{-- Row 1: Date From, Date To, Time From, Time To --}}
        <div class="grid grid-cols-2 md:grid-cols-4 gap-md">
            <div class="space-y-xs">
                <label class="block text-label-sm font-semibold text-secondary uppercase tracking-wide">Date From</label>
                <input type="date" name="date_from" value="{{ request('date_from') }}"
                       class="w-full border border-outline-variant rounded-lg px-md py-sm text-body-sm text-on-surface bg-surface-container-lowest focus:border-primary focus:ring-1 focus:ring-primary/20 outline-none transition-all">
            </div>
            <div class="space-y-xs">
                <label class="block text-label-sm font-semibold text-secondary uppercase tracking-wide">Date To</label>
                <input type="date" name="date_to" value="{{ request('date_to') }}"
                       class="w-full border border-outline-variant rounded-lg px-md py-sm text-body-sm text-on-surface bg-surface-container-lowest focus:border-primary focus:ring-1 focus:ring-primary/20 outline-none transition-all">
            </div>
            <div class="space-y-xs">
                <label class="block text-label-sm font-semibold text-secondary uppercase tracking-wide">Time From</label>
                <input type="time" name="time_from" value="{{ request('time_from') }}"
                       class="w-full border border-outline-variant rounded-lg px-md py-sm text-body-sm text-on-surface bg-surface-container-lowest focus:border-primary focus:ring-1 focus:ring-primary/20 outline-none transition-all">
            </div>
            <div class="space-y-xs">
                <label class="block text-label-sm font-semibold text-secondary uppercase tracking-wide">Time To</label>
                <input type="time" name="time_to" value="{{ request('time_to') }}"
                       class="w-full border border-outline-variant rounded-lg px-md py-sm text-body-sm text-on-surface bg-surface-container-lowest focus:border-primary focus:ring-1 focus:ring-primary/20 outline-none transition-all">
            </div>
        </div>

        {{-- Row 2: Teacher, Student, Duration, Video, Buttons --}}
        <div class="grid grid-cols-2 md:grid-cols-5 gap-md items-end">

            {{-- Teacher searchable --}}
            <div class="space-y-xs"
                 x-data="{
                     search: window._historyFilters.teacherInit,
                     value: window._historyFilters.teacherValue,
                     open: false,
                     options: window._historyFilters.teacherOptions,
                     get filtered() {
                         if (!this.search) return this.options;
                         const q = this.search.toLowerCase();
                         return this.options.filter(o => o.name.toLowerCase().includes(q) || o.code.toLowerCase().includes(q));
                     },
                     select(opt) { this.value = opt.id; this.search = opt.name + ' (' + opt.code + ')'; this.open = false; },
                     clear() { this.value = ''; this.search = ''; }
                 }">
                <label class="block text-label-sm font-semibold text-secondary uppercase tracking-wide">Teacher</label>
                <input type="hidden" name="teacher_id" :value="value">
                <div class="relative">
                    <input type="text" x-model="search"
                           @focus="open = true" @click.outside="open = false"
                           @input="open = true; value = ''"
                           placeholder="Search by name or ID..."
                           class="w-full border border-outline-variant rounded-lg px-md py-sm text-body-sm text-on-surface bg-surface-container-lowest focus:border-primary focus:ring-1 focus:ring-primary/20 outline-none transition-all pr-xl">
                    <button type="button" x-show="value || search" @click="clear()"
                            class="absolute right-sm top-1/2 -translate-y-1/2 text-secondary hover:text-on-surface transition-colors">
                        <span class="material-symbols-outlined text-[16px]">close</span>
                    </button>
                    <div x-show="open" x-cloak
                         class="absolute z-50 w-full mt-xs bg-surface-container-lowest border border-outline-variant rounded-lg shadow-lg max-h-48 overflow-y-auto">
                        <div x-show="filtered.length === 0" class="px-md py-sm text-label-sm text-secondary">No results</div>
                        <template x-for="opt in filtered" :key="opt.id">
                            <div @click="select(opt)"
                                 class="px-md py-sm hover:bg-surface-container-low cursor-pointer flex items-center justify-between gap-sm">
                                <span class="text-body-sm text-on-surface" x-text="opt.name"></span>
                                <span class="text-label-sm text-secondary shrink-0" x-text="opt.code"></span>
                            </div>
                        </template>
                    </div>
                </div>
            </div>

            {{-- Student searchable --}}
            <div class="space-y-xs"
                 x-data="{
                     search: window._historyFilters.studentInit,
                     value: window._historyFilters.studentValue,
                     open: false,
                     options: window._historyFilters.studentOptions,
                     get filtered() {
                         if (!this.search) return this.options;
                         const q = this.search.toLowerCase();
                         return this.options.filter(o => o.name.toLowerCase().includes(q) || o.code.toLowerCase().includes(q));
                     },
                     select(opt) { this.value = opt.id; this.search = opt.name + ' (' + opt.code + ')'; this.open = false; },
                     clear() { this.value = ''; this.search = ''; }
                 }">
                <label class="block text-label-sm font-semibold text-secondary uppercase tracking-wide">Student</label>
                <input type="hidden" name="student_id" :value="value">
                <div class="relative">
                    <input type="text" x-model="search"
                           @focus="open = true" @click.outside="open = false"
                           @input="open = true; value = ''"
                           placeholder="Search by name or ID..."
                           class="w-full border border-outline-variant rounded-lg px-md py-sm text-body-sm text-on-surface bg-surface-container-lowest focus:border-primary focus:ring-1 focus:ring-primary/20 outline-none transition-all pr-xl">
                    <button type="button" x-show="value || search" @click="clear()"
                            class="absolute right-sm top-1/2 -translate-y-1/2 text-secondary hover:text-on-surface transition-colors">
                        <span class="material-symbols-outlined text-[16px]">close</span>
                    </button>
                    <div x-show="open" x-cloak
                         class="absolute z-50 w-full mt-xs bg-surface-container-lowest border border-outline-variant rounded-lg shadow-lg max-h-48 overflow-y-auto">
                        <div x-show="filtered.length === 0" class="px-md py-sm text-label-sm text-secondary">No results</div>
                        <template x-for="opt in filtered" :key="opt.id">
                            <div @click="select(opt)"
                                 class="px-md py-sm hover:bg-surface-container-low cursor-pointer flex items-center justify-between gap-sm">
                                <span class="text-body-sm text-on-surface" x-text="opt.name"></span>
                                <span class="text-label-sm text-secondary shrink-0" x-text="opt.code"></span>
                            </div>
                        </template>
                    </div>
                </div>
            </div>

            {{-- Duration --}}
            <div class="space-y-xs col-span-2 md:col-span-1">
                <label class="block text-label-sm font-semibold text-secondary uppercase tracking-wide">Duration</label>
                <select name="duration"
                        class="w-full border border-outline-variant rounded-lg px-md py-sm text-body-sm text-on-surface bg-surface-container-lowest focus:border-primary focus:ring-1 focus:ring-primary/20 outline-none transition-all">
                    <option value="">All</option>
                    <option value="25" {{ request('duration') == '25' ? 'selected' : '' }}>25 min</option>
                    <option value="50" {{ request('duration') == '50' ? 'selected' : '' }}>50 min</option>
                    <option value="90" {{ request('duration') == '90' ? 'selected' : '' }}>90 min</option>
                </select>
            </div>

            {{-- Video --}}
            <div class="space-y-xs">
                <label class="block text-label-sm font-semibold text-secondary uppercase tracking-wide">Video</label>
                <select name="video"
                        class="w-full border border-outline-variant rounded-lg px-md py-sm text-body-sm text-on-surface bg-surface-container-lowest focus:border-primary focus:ring-1 focus:ring-primary/20 outline-none transition-all">
                    <option value="">All</option>
                    <option value="none" {{ request('video') == 'none' ? 'selected' : '' }}>No video</option>
                    <option value="youtube" {{ request('video') == 'youtube' ? 'selected' : '' }}>YouTube video</option>
                    <option value="server" {{ request('video') == 'server' ? 'selected' : '' }}>Server video</option>
                </select>
            </div>

            {{-- P2T total + Buttons --}}
            <div class="flex items-end gap-sm">
                <div class="shrink-0">
                    <label class="block text-label-sm font-semibold text-secondary uppercase tracking-wide">P2T</label>
                    <div class="px-md py-sm bg-surface-container border border-outline-variant rounded-lg text-body-sm font-semibold text-on-surface whitespace-nowrap">
                        {{ $p2tTotal }}
                    </div>
                </div>
                <button type="submit"
                        class="inline-flex items-center gap-xs bg-primary-container text-on-primary font-label-md px-md py-sm rounded-lg hover:brightness-110 transition-all active:scale-95 shrink-0">
                    <span class="material-symbols-outlined text-[16px]">filter_alt</span>
                    Filter
                </button>
                @if(request()->anyFilled(['teacher_id', 'student_id', 'date_from', 'date_to', 'time_from', 'time_to', 'duration', 'video']))
                    <a href="{{ route('manager.histories.index') }}"
                       class="inline-flex items-center px-sm py-sm text-secondary hover:text-on-surface transition-colors shrink-0"
                       title="Clear filters">
                        <span class="material-symbols-outlined text-[18px]">close</span>
                    </a>
                @endif
            </div>
        </div>
    </form>

    <div class="bg-surface-container-lowest border border-outline-variant rounded-xl shadow-sm overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full">
                <thead>
                    <tr class="border-b border-outline-variant bg-surface-container-low">
                        <th class="px-md py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide whitespace-nowrap">Session</th>
                        <th class="px-md py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">Teacher</th>
                        <th class="px-md py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">Student</th>
                        <th class="px-md py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">P2T</th>
                        <th class="px-md py-md text-left text-label-sm font-semibold text-secondary uppercase tracking-wide">Details</th>
                        <th class="px-md py-md text-right text-label-sm font-semibold text-secondary uppercase tracking-wide">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-outline-variant">
                    @forelse($histories as $history)
                        <tr class="hover:bg-surface-container-low transition-colors">

                            {{-- Session: date + time --}}
                            <td class="px-md py-md whitespace-nowrap align-top">
                                <p class="text-body-sm font-semibold text-on-surface">{{ $history->taught_date->format('d/m/Y') }}</p>
                                <p class="text-label-sm text-secondary mt-xs">{{ $history->time_from }} – {{ $history->time_to }}</p>
                            </td>

                            {{-- Teacher --}}
                            <td class="px-md py-md align-top whitespace-nowrap">
                                <div class="flex items-start gap-xs">
                                    <span class="material-symbols-outlined text-[14px] text-secondary mt-[3px] shrink-0">school</span>
                                    <div>
                                        <p class="text-body-sm font-semibold text-on-surface">{{ $history->teacher->user->name }}</p>
                                        <p class="text-label-sm text-secondary">{{ $history->teacher->teacher_id }}</p>
                                    </div>
                                </div>
                            </td>

                            {{-- Student --}}
                            <td class="px-md py-md align-top whitespace-nowrap">
                                <div class="flex items-start gap-xs">
                                    <span class="material-symbols-outlined text-[14px] text-secondary mt-[3px] shrink-0">person</span>
                                    <div>
                                        <p class="text-body-sm font-semibold text-on-surface">{{ $history->student->user->name }}</p>
                                        <p class="text-label-sm text-secondary">{{ $history->student->student_id }}</p>
                                    </div>
                                </div>
                            </td>

                            {{-- P2T --}}
                            <td class="px-md py-md align-top">
                                @php $badge = $history->p2tBadge(); @endphp
                                @if($history->p2t_amount === null)
                                    <span id="p2t-badge-{{ $history->id }}"
                                          class="inline-flex items-center justify-center min-w-[2.5rem] px-sm py-xs rounded-full text-label-sm font-semibold {{ $badge['class'] }}">
                                        {{ $badge['label'] }}
                                    </span>
                                @else
                                    <button type="button"
                                            id="p2t-badge-{{ $history->id }}"
                                            onclick="toggleP2tPaid({{ $history->id }})"
                                            title="Click to update P2T"
                                            class="inline-flex items-center justify-center min-w-[2.5rem] px-sm py-xs rounded-full text-label-sm font-semibold hover:brightness-95 transition-all {{ $badge['class'] }}">
                                        {{ $badge['label'] }}
                                    </button>
                                @endif
                            </td>

                            {{-- Details: lesson, duration, video, note --}}
                            <td class="px-md py-md align-top">
                                <div class="flex items-center gap-sm flex-wrap">
                                    <span class="text-label-sm font-semibold text-on-surface">
                                        Lesson {{ str_pad($history->lesson_number, 2, '0', STR_PAD_LEFT) }}
                                    </span>
                                    <span class="text-label-sm bg-surface-container px-sm py-xs rounded-full text-secondary whitespace-nowrap">
                                        {{ $history->duration }} min
                                    </span>
                                    @if($history->video_path)
                                        <a href="{{ route('manager.histories.video', $history) }}"
                                           class="inline-flex items-center gap-xs text-label-sm text-primary hover:underline whitespace-nowrap">
                                            <span class="material-symbols-outlined text-[14px]">download</span>
                                            Video
                                        </a>
                                    @elseif($history->video_link)
                                        <a href="{{ $history->video_link }}" target="_blank" rel="noopener"
                                           class="inline-flex items-center gap-xs text-label-sm text-sky-600 hover:underline whitespace-nowrap">
                                            <span class="material-symbols-outlined text-[14px]">play_circle</span>
                                            Video
                                        </a>
                                    @endif
                                </div>
                                @if($history->note)
                                    <p class="text-label-sm text-secondary mt-xs">{{ Str::limit($history->note, 4) }}</p>
                                @endif
                                @if($history->homework_link)
                                    <a href="{{ $history->homework_link }}" target="_blank" rel="noopener noreferrer"
                                       class="inline-flex items-center gap-xs text-label-sm text-primary hover:underline mt-xs">
                                        <span class="material-symbols-outlined text-[14px]">link</span>
                                        Homework link
                                    </a>
                                @endif
                            </td>

                            {{-- Actions --}}
                            <td class="px-md py-md align-top">
                                <div class="flex items-center justify-end gap-xs">
                                    <a href="{{ route('manager.histories.show', $history) }}"
                                       class="inline-flex items-center gap-xs text-label-sm text-secondary hover:text-on-surface px-sm py-xs rounded-lg hover:bg-surface-container transition-colors whitespace-nowrap">
                                        <span class="material-symbols-outlined text-[16px]">visibility</span>
                                        View
                                    </a>
                                    <a href="{{ route('manager.histories.edit', $history) }}"
                                       class="inline-flex items-center gap-xs text-label-sm text-primary hover:text-on-surface px-sm py-xs rounded-lg hover:bg-surface-container transition-colors whitespace-nowrap">
                                        <span class="material-symbols-outlined text-[16px]">edit</span>
                                        Edit
                                    </a>
                                    <form id="del-history-{{ $history->id }}" method="POST" action="{{ route('manager.histories.destroy', $history) }}">
                                        @csrf @method('DELETE')
                                    </form>
                                    <button type="button"
                                            @click="$store.confirmModal.show('Delete this teaching history record? Any uploaded video will also be removed.', 'del-history-{{ $history->id }}')"
                                            class="inline-flex items-center gap-xs text-label-sm text-error hover:text-on-surface px-sm py-xs rounded-lg hover:bg-error-container/30 transition-colors whitespace-nowrap">
                                        <span class="material-symbols-outlined text-[16px]">delete</span>
                                        Delete
                                    </button>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-lg py-2xl text-center">
                                <div class="flex flex-col items-center gap-md text-secondary">
                                    <span class="material-symbols-outlined text-[48px] opacity-30">history_edu</span>
                                    <p class="text-body-md">No teaching histories found.</p>
                                </div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($histories->hasPages())
            <div class="px-lg py-md border-t border-outline-variant">
                {{ $histories->links() }}
            </div>
        @endif
    </div>

<script>
async function toggleP2tPaid(id) {
    const res = await fetch(`/manager/histories/${id}/toggle-p2t-paid`, {
        method: 'PATCH',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
            'Accept': 'application/json',
        },
    });
    if (!res.ok) return;
    const badge = await res.json();
    const el = document.getElementById('p2t-badge-' + id);
    if (el) {
        el.textContent = badge.label;
        el.className = 'inline-flex items-center justify-center min-w-[2.5rem] px-sm py-xs rounded-full text-label-sm font-semibold hover:brightness-95 transition-all ' + badge.class;
    }
}
</script>
</x-app-layout>
