<?php

namespace App\Http\Controllers\Manager;

use App\Http\Controllers\Controller;
use App\Models\Schedule;
use App\Models\Student;
use App\Models\Teacher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

class ScheduleController extends Controller
{
    public function index(Request $request): View
    {
        $query = Schedule::with('teacher.user', 'student.user');

        if ($request->filled('teacher_id')) {
            $query->where('teacher_id', $request->teacher_id);
        }
        if ($request->filled('student_id')) {
            $query->where('student_id', $request->student_id);
        }
        if ($request->filled('day_of_week')) {
            $query->where('day_of_week', $request->day_of_week);
        }
        if ($request->filled('time_from')) {
            $query->where('start_time', '>=', $request->time_from);
        }
        if ($request->filled('time_to')) {
            $query->where('start_time', '<=', $request->time_to);
        }

        $schedules = $query->orderByRaw("CASE day_of_week
            WHEN 'mon' THEN 1 WHEN 'tue' THEN 2 WHEN 'wed' THEN 3
            WHEN 'thu' THEN 4 WHEN 'fri' THEN 5 WHEN 'sat' THEN 6
            WHEN 'sun' THEN 7 END")
            ->orderBy('start_time')
            ->paginate(10)
            ->withQueryString();

        $teachers = Teacher::with('user')->orderBy('id')->get();
        $students = Student::with('user')->orderBy('id')->get();

        return view('manager.schedules.index', compact('schedules', 'teachers', 'students'));
    }

    public function create(): View
    {
        $teachers = Teacher::with('user')->orderBy('id')->get();
        $students = Student::with('user')->orderBy('id')->get();

        return view('manager.schedules.create', compact('teachers', 'students'));
    }

    public function store(Request $request): RedirectResponse
    {
        $today = now('Asia/Ho_Chi_Minh')->toDateString();

        $data = $request->validate([
            'teacher_id'  => ['required', 'exists:teachers,id'],
            'student_id'  => ['required', 'exists:students,id'],
            'day_of_week' => ['required', 'in:mon,tue,wed,thu,fri,sat,sun'],
            'start_time'  => ['required', 'date_format:H:i'],
            'end_time'    => ['required', 'date_format:H:i', 'after:start_time'],
            'default_p2t_amount' => ['nullable', 'integer', 'min:0', 'max:999'],
            'is_temporary' => ['required', 'boolean'],
            'starts_on'   => ['exclude_unless:is_temporary,1', 'nullable', 'date', "after_or_equal:{$today}", 'before_or_equal:expires_on'],
            'expires_on'  => ['required_if:is_temporary,1', 'nullable', 'date', "after_or_equal:{$today}"],
        ]);

        if ($data['is_temporary']) {
            $data['starts_on'] = $data['starts_on'] ?? $today;
        } else {
            $data['expires_on'] = null;
            $data['starts_on'] = null;
        }

        if ($error = Schedule::conflictsWith($data)) {
            return back()->withInput()->withErrors(['start_time' => $error]);
        }

        Schedule::create($data);

        return redirect()->route('manager.schedules.index')
            ->with('success', 'Schedule created successfully.');
    }

    public function edit(Schedule $schedule): View
    {
        $schedule->load('teacher.user', 'student.user');
        $teachers = Teacher::with('user')->orderBy('id')->get();
        $students = Student::with('user')->orderBy('id')->get();

        return view('manager.schedules.edit', compact('schedule', 'teachers', 'students'));
    }

    public function update(Request $request, Schedule $schedule): RedirectResponse
    {
        $today = now('Asia/Ho_Chi_Minh')->toDateString();

        $rules = [
            'teacher_id'  => ['required', 'exists:teachers,id'],
            'student_id'  => ['required', 'exists:students,id'],
            'day_of_week' => ['required', 'in:mon,tue,wed,thu,fri,sat,sun'],
            'start_time'  => ['required', 'date_format:H:i'],
            'end_time'    => ['required', 'date_format:H:i', 'after:start_time'],
            'default_p2t_amount' => ['nullable', 'integer', 'min:0', 'max:999'],
        ];

        // A schedule's Type (Permanent/Temporary) is fixed at creation and cannot
        // be changed via edit — only its expiry date remains editable, and only
        // when the schedule already is Temporary. It must never precede the
        // schedule's own (also fixed) starts_on, or a future-dated substitute
        // could be saved with an inverted, already-expired range.
        $expiresOnFloor = $schedule->starts_on && $schedule->starts_on->toDateString() > $today
            ? $schedule->starts_on->toDateString()
            : $today;

        $rules['expires_on'] = $schedule->is_temporary
            ? ['required', 'date', "after_or_equal:{$expiresOnFloor}"]
            : ['nullable'];

        $data = $request->validate($rules);

        $data['is_temporary'] = $schedule->is_temporary;
        $data['starts_on'] = $schedule->starts_on?->toDateString();
        if (! $data['is_temporary']) {
            $data['expires_on'] = null;
        }

        $slotUnchanged = (int) $schedule->teacher_id === (int) $data['teacher_id']
            && (int) $schedule->student_id === (int) $data['student_id']
            && $schedule->day_of_week === $data['day_of_week']
            && substr($schedule->start_time, 0, 5) === $data['start_time']
            && substr($schedule->end_time, 0, 5) === $data['end_time'];

        if (! ($schedule->isPausedToday() && $slotUnchanged) && $error = Schedule::conflictsWith($data, $schedule->id)) {
            return back()->withInput()->withErrors(['start_time' => $error]);
        }

        $oldTeacherId = (int) $schedule->teacher_id;
        $oldStudentId = (int) $schedule->student_id;

        $schedule->update($data);

        if ($oldTeacherId !== (int) $data['teacher_id'] || $oldStudentId !== (int) $data['student_id']) {
            Schedule::cleanupOrphanedClassLink($oldTeacherId, $oldStudentId);
        }

        return redirect()->route('manager.schedules.index')
            ->with('success', 'Schedule updated successfully.');
    }

    public function pause(Request $request, Schedule $schedule): JsonResponse
    {
        if ($schedule->is_temporary) {
            return response()->json(['errors' => ['schedule' => ['A Temporary schedule cannot be paused directly — edit it to reassign, or let it expire automatically.']]], 422);
        }

        $today = now('Asia/Ho_Chi_Minh')->toDateString();

        $validator = Validator::make($request->all(), [
            'paused_from' => ['required', 'date', "after_or_equal:{$today}"],
            'paused_until' => ['required', 'date', 'after_or_equal:paused_from'],
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $data = $validator->validated();

        if ($error = Schedule::temporarySubstituteOutsidePauseWindow($schedule, $data['paused_from'], $data['paused_until'])) {
            return response()->json(['errors' => ['schedule' => [$error]]], 422);
        }

        $schedule->update($data);

        return response()->json([
            'paused_from' => $schedule->paused_from->toDateString(),
            'paused_until' => $schedule->paused_until->toDateString(),
        ]);
    }

    public function resume(Schedule $schedule): JsonResponse
    {
        if ($schedule->is_temporary) {
            return response()->json(['errors' => ['schedule' => ['A Temporary schedule cannot be resumed directly — edit it to reassign, or let it expire automatically.']]], 422);
        }

        $data = [
            'day_of_week' => $schedule->day_of_week,
            'start_time' => $schedule->start_time,
            'end_time' => $schedule->end_time,
            'teacher_id' => $schedule->teacher_id,
            'student_id' => $schedule->student_id,
        ];

        if ($error = Schedule::conflictsWith($data, $schedule->id)) {
            return response()->json(['errors' => ['schedule' => [$error]]], 422);
        }

        $schedule->update(['paused_from' => null, 'paused_until' => null]);

        return response()->json(['paused' => false]);
    }

    public function destroy(Schedule $schedule): RedirectResponse
    {
        $schedule->delete();

        return redirect()->route('manager.schedules.index')
            ->with('success', 'Schedule deleted successfully.');
    }
}
