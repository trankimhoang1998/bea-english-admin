<?php

namespace App\Http\Controllers\Teacher;

use App\Http\Controllers\Controller;
use App\Models\ClassLink;
use App\Models\Schedule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ClassLinkController extends Controller
{
    private function teacher()
    {
        $teacher = auth()->user()->teacher;
        abort_unless($teacher, 403);
        return $teacher;
    }

    public function store(Request $request): RedirectResponse
    {
        $teacher = $this->teacher();

        $data = $request->validate([
            'student_id' => ['required', 'integer', 'exists:students,id'],
            'class_id'   => ['nullable', 'string', 'max:100'],
            'class_link' => ['nullable', 'url', 'max:500'],
            'expires_on' => ['nullable', 'date'],
        ]);

        // Ensure this student is actually, currently taught by this teacher —
        // not a not-yet-started or paused arrangement they can't act on right now.
        $today = now('Asia/Ho_Chi_Minh')->toDateString();
        abort_unless(
            Schedule::where('teacher_id', $teacher->id)
                ->where('student_id', $data['student_id'])
                ->effectiveOn($today)
                ->notPausedOn($today)
                ->exists(),
            403
        );

        ClassLink::updateOrCreate(
            ['teacher_id' => $teacher->id, 'student_id' => $data['student_id']],
            ['class_id' => $data['class_id'] ?? null, 'class_link' => $data['class_link'] ?? null, 'expires_on' => $data['expires_on'] ?? null]
        );

        return back()->with('success', 'Class link saved.');
    }

    public function update(Request $request, ClassLink $classLink): RedirectResponse
    {
        $teacher = $this->teacher();
        abort_unless($classLink->teacher_id === $teacher->id, 403);

        $data = $request->validate([
            'class_id'   => ['nullable', 'string', 'max:100'],
            'class_link' => ['nullable', 'url', 'max:500'],
            'expires_on' => ['nullable', 'date'],
        ]);
        $classLink->update($data);

        return back()->with('success', 'Class link updated.');
    }

    public function destroy(ClassLink $classLink): RedirectResponse
    {
        $teacher = $this->teacher();
        abort_unless($classLink->teacher_id === $teacher->id, 403);

        $classLink->update(['class_id' => null, 'class_link' => null, 'expires_on' => null]);

        return back()->with('success', 'Class link cleared.');
    }
}
