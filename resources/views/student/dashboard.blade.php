<x-app-layout>
    <x-slot name="title">Dashboard | BEA English</x-slot>
    <x-slot name="header">
        <div>
            <h1 class="font-bold text-headline-sm text-on-surface">My Dashboard</h1>
            <p class="text-label-sm text-secondary mt-xs">Welcome back, {{ $student->user->name }}</p>
        </div>
    </x-slot>

    <div class="space-y-lg">
        {{-- Student info card --}}
        <div class="bg-surface-container-lowest border border-outline-variant rounded-xl shadow-sm p-lg">
            <div class="flex items-center gap-md mb-lg">
                <div class="w-14 h-14 rounded-full bg-tertiary/10 flex items-center justify-center">
                    <span class="material-symbols-outlined text-[28px] text-tertiary">person</span>
                </div>
                <div>
                    <h2 class="font-bold text-headline-sm text-on-surface">{{ $student->user->name }}</h2>
                    <p class="text-label-sm text-secondary">{{ $student->student_id }}</p>
                </div>
            </div>
            <dl class="grid grid-cols-2 sm:grid-cols-3 gap-md">
                <div class="bg-surface-container-low rounded-xl p-md">
                    <dt class="text-label-sm text-secondary mb-xs">Age</dt>
                    <dd class="font-semibold text-body-sm text-on-surface">{{ $student->age }}</dd>
                </div>
                <div class="bg-surface-container-low rounded-xl p-md">
                    <dt class="text-label-sm text-secondary mb-xs">Course</dt>
                    <dd class="font-semibold text-body-sm text-on-surface">{{ $student->course }}</dd>
                </div>
                <div class="bg-surface-container-low rounded-xl p-md col-span-2 sm:col-span-1">
                    <dt class="text-label-sm text-secondary mb-xs">Student ID</dt>
                    <dd class="font-semibold text-body-sm text-on-surface">{{ $student->student_id }}</dd>
                </div>
            </dl>
        </div>

        {{-- Weekly Learning Schedule --}}
        <div class="bg-surface-container-lowest border border-outline-variant rounded-xl shadow-sm overflow-hidden">
            <div class="flex items-center gap-sm px-lg py-md border-b border-outline-variant">
                <span class="material-symbols-outlined text-primary text-[20px]">calendar_month</span>
                <h2 class="font-semibold text-headline-sm text-on-surface">Weekly Learning Schedule</h2>
            </div>

            @php
                $dayKeys = ['mon','tue','wed','thu','fri','sat','sun'];
                $dayLabels = ['mon'=>'Mon','tue'=>'Tue','wed'=>'Wed','thu'=>'Thu','fri'=>'Fri','sat'=>'Sat','sun'=>'Sun'];

                $palette = [
                    ['bg'=>'bg-blue-100',   'text'=>'text-blue-800',   'border'=>'border-blue-200',   'dot'=>'bg-blue-400'],
                    ['bg'=>'bg-violet-100', 'text'=>'text-violet-800', 'border'=>'border-violet-200', 'dot'=>'bg-violet-400'],
                    ['bg'=>'bg-emerald-100','text'=>'text-emerald-800','border'=>'border-emerald-200','dot'=>'bg-emerald-400'],
                    ['bg'=>'bg-amber-100',  'text'=>'text-amber-800',  'border'=>'border-amber-200',  'dot'=>'bg-amber-400'],
                    ['bg'=>'bg-rose-100',   'text'=>'text-rose-800',   'border'=>'border-rose-200',   'dot'=>'bg-rose-400'],
                    ['bg'=>'bg-cyan-100',   'text'=>'text-cyan-800',   'border'=>'border-cyan-200',   'dot'=>'bg-cyan-400'],
                    ['bg'=>'bg-orange-100', 'text'=>'text-orange-800', 'border'=>'border-orange-200', 'dot'=>'bg-orange-400'],
                    ['bg'=>'bg-pink-100',   'text'=>'text-pink-800',   'border'=>'border-pink-200',   'dot'=>'bg-pink-400'],
                ];

                $allTeacherIds = $student->schedules->pluck('teacher_id')->unique()->values();
                $teacherColorMap = $allTeacherIds->mapWithKeys(
                    fn($id, $idx) => [$id => $palette[$idx % count($palette)]]
                )->toArray();

                $scheduledTeachers = $student->schedules->unique('teacher_id')
                    ->map(fn($s) => ['id' => $s->teacher_id, 'name' => $s->teacher->user->name, 'code' => $s->teacher->teacher_id])
                    ->values();

                $slots = $student->schedules->map(fn($s) => $s->start_time . '-' . $s->end_time)->unique()->sort()->values();
                $lookup = [];
                foreach ($student->schedules as $s) {
                    $key = $s->start_time . '-' . $s->end_time . '-' . $s->day_of_week;
                    $lookup[$key] = $s;
                }
            @endphp

            @if($slots->isEmpty())
                <div class="flex flex-col items-center py-xl text-secondary">
                    <span class="material-symbols-outlined text-[40px] mb-md opacity-30">calendar_month</span>
                    <p class="text-body-sm">No schedule assigned yet.</p>
                </div>
            @else
                {{-- Teacher legend --}}
                @if($scheduledTeachers->count() > 1)
                    <div class="flex flex-wrap gap-md px-lg py-sm border-b border-outline-variant bg-surface-container-low/40">
                        @foreach($scheduledTeachers as $sl)
                            @php $lc = $teacherColorMap[$sl['id']] ?? $palette[0]; @endphp
                            <span class="inline-flex items-center gap-xs text-label-sm {{ $lc['text'] }}">
                                <span class="w-2.5 h-2.5 rounded-full {{ $lc['dot'] }} shrink-0"></span>
                                {{ $sl['name'] }}
                                <span class="opacity-60 text-[11px]">({{ $sl['code'] }})</span>
                            </span>
                        @endforeach
                    </div>
                @endif
                <div class="overflow-x-auto">
                    <table class="w-full text-body-sm">
                        <thead class="bg-surface-container-low border-b border-outline-variant">
                            <tr>
                                <th class="px-md py-sm text-left text-label-sm font-semibold text-secondary w-28">Time</th>
                                @foreach($dayKeys as $d)
                                    <th class="px-md py-sm text-center text-label-sm font-semibold text-secondary uppercase">{{ $dayLabels[$d] }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-outline-variant">
                            @foreach($slots as $slot)
                                @php
                                    [$startRaw, $endRaw] = explode('-', $slot, 2);
                                    $startDisplay = substr($startRaw, 0, 5);
                                    $endDisplay   = substr($endRaw,   0, 5);
                                @endphp
                                <tr class="hover:bg-surface-container-low/50 transition-colors">
                                    <td class="px-md py-sm font-mono text-label-sm text-secondary whitespace-nowrap">
                                        {{ $startDisplay }}–{{ $endDisplay }}
                                    </td>
                                    @foreach($dayKeys as $dayKey)
                                        @php $schedule = $lookup[$slot . '-' . $dayKey] ?? null; @endphp
                                        <td class="px-md py-sm text-center">
                                            @if($schedule)
                                                @php $c = $teacherColorMap[$schedule->teacher_id] ?? $palette[0]; @endphp
                                                <div class="inline-flex flex-col items-center px-sm py-xs {{ $c['bg'] }} {{ $c['text'] }} rounded-lg text-label-sm leading-tight border {{ $c['border'] }} {{ $schedule->isPausedToday() ? 'opacity-40' : '' }}">
                                                    <span class="font-semibold">{{ $schedule->teacher->user->name }}</span>
                                                    <span class="text-[11px] opacity-60">{{ $schedule->teacher->teacher_id }}</span>
                                                    @if($schedule->isPausedToday())
                                                        <span class="text-[10px] font-bold text-error">Off</span>
                                                    @endif
                                                    @if($schedule->is_temporary)
                                                        <span class="text-[10px] font-bold text-primary">Temp</span>
                                                    @endif
                                                </div>
                                            @else
                                                <span class="text-outline-variant">—</span>
                                            @endif
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        {{-- Class Links --}}
        @if($student->classLinks->isNotEmpty())
            <div class="bg-surface-container-lowest border border-outline-variant rounded-xl shadow-sm overflow-hidden">
                <div class="flex items-center gap-sm px-lg py-md border-b border-outline-variant">
                    <span class="material-symbols-outlined text-primary text-[20px]">video_call</span>
                    <h2 class="font-semibold text-headline-sm text-on-surface">Your Class Link{{ $student->classLinks->count() > 1 ? 's' : '' }}</h2>
                </div>
                <div class="divide-y divide-outline-variant">
                    @foreach($student->classLinks as $cl)
                        <div class="px-lg py-md space-y-sm" x-data="{ copied: false }">
                            {{-- Teacher --}}
                            <div class="flex items-center gap-sm">
                                <div class="w-7 h-7 rounded-full bg-tertiary/10 flex items-center justify-center shrink-0">
                                    <span class="material-symbols-outlined text-[14px] text-tertiary">person</span>
                                </div>
                                <p class="font-semibold text-body-sm text-on-surface">{{ $cl->teacher->user->name }}</p>
                                @if($cl->has_permanent_schedule)
                                    <span class="inline-flex items-center px-sm py-2xs rounded-full text-label-sm font-semibold bg-primary/10 text-primary">Permanent</span>
                                @endif
                                @if($cl->has_temporary_schedule)
                                    <span class="inline-flex items-center px-sm py-2xs rounded-full text-label-sm font-semibold bg-tertiary/10 text-tertiary">Temporary</span>
                                @endif
                            </div>
                            {{-- Class ID --}}
                            <div class="flex items-center gap-sm">
                                <p class="text-[10px] font-semibold text-secondary shrink-0">Class ID:</p>
                                @if($cl->class_id)
                                <div class="flex items-center gap-xs bg-surface-container-low border border-outline-variant rounded-lg px-sm py-xs">
                                    <span class="font-mono text-body-sm font-bold text-on-surface tracking-wider">{{ $cl->class_id }}</span>
                                    <button type="button"
                                            @click="navigator.clipboard.writeText('{{ $cl->class_id }}'); copied = true; setTimeout(() => copied = false, 2000)"
                                            :class="copied ? 'text-primary' : 'text-secondary hover:text-on-surface'"
                                            class="inline-flex items-center gap-xs text-label-sm transition-colors pl-xs border-l border-outline-variant"
                                            title="Copy Class ID">
                                        <span class="material-symbols-outlined text-[14px]" x-text="copied ? 'check' : 'content_copy'">content_copy</span>
                                        <span x-text="copied ? 'Copied!' : 'Copy'"></span>
                                    </button>
                                </div>
                                @else
                                <p class="text-body-sm text-secondary/60 italic">Not available yet</p>
                                @endif
                            </div>
                            {{-- Class Link + Join --}}
                            <div class="flex items-center gap-sm">
                                <p class="text-[10px] font-semibold text-secondary shrink-0">Class Link:</p>
                                @if($cl->class_link)
                                <div class="flex items-center gap-sm min-w-0 flex-1">
                                    <a href="{{ $cl->class_link }}" target="_blank" rel="noopener"
                                       class="text-body-sm text-primary hover:underline break-all min-w-0">{{ $cl->class_link }}</a>
                                    <a href="{{ $cl->class_link }}" target="_blank" rel="noopener"
                                       class="inline-flex items-center gap-xs bg-primary-container text-on-primary font-semibold text-label-md px-md py-sm rounded-xl hover:brightness-110 transition-all active:scale-95 shrink-0">
                                        <span class="material-symbols-outlined text-[18px]">video_call</span>
                                        Join
                                    </a>
                                </div>
                                @else
                                <p class="text-body-sm text-secondary/60 italic">Not available yet</p>
                                @endif
                            </div>
                            @if($cl->expires_on)
                                <span class="inline-flex items-center gap-xs bg-orange-50 border border-orange-200 rounded-lg px-sm py-xs text-label-sm font-semibold text-orange-700">
                                    <span class="material-symbols-outlined text-[14px]">event_busy</span>
                                    Expires {{ $cl->expires_on->format('d/m/Y') }}
                                </span>
                            @endif
                        </div>
                    @endforeach
                </div>
            </div>
        @endif

        {{-- Quick links --}}
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-md">
            <a href="{{ route('student.history.index') }}"
               class="flex items-center gap-md p-lg bg-surface-container-lowest border border-outline-variant rounded-xl hover:border-primary hover:bg-surface-container-low transition-all group">
                <div class="w-10 h-10 rounded-lg bg-primary/10 flex items-center justify-center">
                    <span class="material-symbols-outlined text-primary text-[20px]">history_edu</span>
                </div>
                <div>
                    <p class="font-semibold text-body-sm text-on-surface group-hover:text-primary transition-colors">My Learning History</p>
                    <p class="text-label-sm text-secondary">View all past lessons and recordings</p>
                </div>
                <span class="material-symbols-outlined text-secondary text-[18px] ml-auto group-hover:text-primary transition-colors">arrow_forward</span>
            </a>
            <a href="{{ route('student.materials.index') }}"
               class="flex items-center gap-md p-lg bg-surface-container-lowest border border-outline-variant rounded-xl hover:border-primary hover:bg-surface-container-low transition-all group">
                <div class="w-10 h-10 rounded-lg bg-tertiary/10 flex items-center justify-center">
                    <span class="material-symbols-outlined text-tertiary text-[20px]">folder_open</span>
                </div>
                <div>
                    <p class="font-semibold text-body-sm text-on-surface group-hover:text-primary transition-colors">Learning Materials</p>
                    <p class="text-label-sm text-secondary">Download resources</p>
                </div>
                <span class="material-symbols-outlined text-secondary text-[18px] ml-auto group-hover:text-primary transition-colors">arrow_forward</span>
            </a>
        </div>
    </div>
</x-app-layout>
