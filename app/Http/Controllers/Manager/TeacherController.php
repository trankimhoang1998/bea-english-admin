<?php

namespace App\Http\Controllers\Manager;

use App\Http\Controllers\Controller;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class TeacherController extends Controller
{
    public function index(Request $request): View
    {
        $query = Teacher::with(['user', 'latestActionNote'])
            ->whereNewestActionStatus($request->input('status'));

        if ($request->filled('search')) {
            $s = $request->search;
            $query->where(function ($q) use ($s) {
                $q->whereHas('user', fn($u) => $u->where('name', 'like', "%{$s}%"))
                  ->orWhere('teacher_id', 'like', "%{$s}%");
            });
        }

        $teachers = $query->latest()->paginate(10)->withQueryString();

        return view('manager.teachers.index', compact('teachers'));
    }

    public function create(): View
    {
        return view('manager.teachers.create');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name'        => ['required', 'string', 'max:255'],
            'password'    => ['required', 'string', 'min:8'],
            'teacher_id'  => ['required', 'string', 'max:50', 'unique:teachers,teacher_id', Rule::unique('users', 'username')],
            'experience'  => ['required', 'string', 'max:100'],
        ]);

        $user = User::create([
            'name'     => $data['name'],
            'username' => $data['teacher_id'],
            'password' => Hash::make($data['password']),
            'role'     => 'teacher',
        ]);

        Teacher::create([
            'user_id'    => $user->id,
            'teacher_id' => $data['teacher_id'],
            'experience' => $data['experience'],
        ]);

        return redirect()->route('manager.teachers.index')
            ->with('success', 'Teacher created successfully.');
    }

    public function show(Teacher $teacher, Request $request): View
    {
        $teacher->load('user', 'schedules.student.user', 'actionNotes');

        $historyStudentIds = $teacher->teachingHistories()->distinct()->pluck('student_id');

        $historyStudents = \App\Models\Student::with('user')
            ->whereIn('id', $historyStudentIds)
            ->get()
            ->map(fn($s) => ['id' => $s->id, 'name' => $s->user->name])
            ->sortBy('name')
            ->values();

        $totalHistories = $teacher->teachingHistories()->count();

        $query = $teacher->teachingHistories()->with('student.user')->orderByDesc('taught_date')->orderByDesc('time_from');
        if ($request->filled('student_id')) $query->where('student_id', $request->student_id);
        if ($request->filled('date_from'))  $query->whereDate('taught_date', '>=', $request->date_from);
        if ($request->filled('date_to'))    $query->whereDate('taught_date', '<=', $request->date_to);
        if ($request->filled('duration'))   $query->where('duration', $request->duration);
        if ($request->filled('time_from'))  $query->where('time_from', '>=', $request->time_from);
        if ($request->filled('time_to'))    $query->where('time_to', '<=', $request->time_to);

        $p2tTotal  = (clone $query)->sum('p2t_amount');
        $histories = $query->paginate(20)->withQueryString();

        return view('manager.teachers.show', compact('teacher', 'histories', 'historyStudents', 'historyStudentIds', 'totalHistories', 'p2tTotal'));
    }

    public function edit(Teacher $teacher): View
    {
        $teacher->load('user');

        return view('manager.teachers.edit', compact('teacher'));
    }

    public function update(Request $request, Teacher $teacher): RedirectResponse
    {
        $teacher->load('user');

        $data = $request->validate([
            'name'         => ['required', 'string', 'max:255'],
            'password'     => ['nullable', 'string', 'min:8'],
            'teacher_id'   => ['required', 'string', 'max:50', Rule::unique('teachers', 'teacher_id')->ignore($teacher->id), Rule::unique('users', 'username')->ignore($teacher->user_id)],
            'experience'   => ['required', 'string', 'max:100'],
            'voov_account' => ['nullable', 'string', 'max:2000'],
        ]);

        $userUpdate = ['name' => $data['name']];
        // Only sync the login username when teacher_id actually changes.
        if ($data['teacher_id'] !== $teacher->teacher_id) {
            $userUpdate['username'] = $data['teacher_id'];
        }
        if (!empty($data['password'])) {
            $userUpdate['password'] = Hash::make($data['password']);
        }
        $teacher->user->update($userUpdate);

        $teacher->update([
            'teacher_id'   => $data['teacher_id'],
            'experience'   => $data['experience'],
            // Absent field keeps the current value; an empty one clears it.
            'voov_account' => array_key_exists('voov_account', $data) ? ($data['voov_account'] ?: null) : $teacher->voov_account,
        ]);

        return redirect()->route('manager.teachers.index')
            ->with('success', 'Teacher updated successfully.');
    }

    public function toggleShowP2t(Teacher $teacher): JsonResponse
    {
        $teacher->update(['show_p2t' => ! $teacher->show_p2t]);

        return response()->json(['show_p2t' => $teacher->show_p2t]);
    }

    public function destroy(Teacher $teacher): RedirectResponse
    {
        if ($teacher->teachingHistories()->exists()) {
            return redirect()->route('manager.teachers.index')
                ->with('error', 'Cannot delete teacher: they have existing teaching history records.');
        }

        $user = $teacher->user;
        $teacher->schedules()->delete();
        $teacher->actionNotes()->delete();
        $teacher->delete();
        $user->delete();

        return redirect()->route('manager.teachers.index')
            ->with('success', 'Teacher deleted successfully.');
    }
}
