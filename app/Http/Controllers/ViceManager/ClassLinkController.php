<?php

namespace App\Http\Controllers\ViceManager;

use App\Http\Controllers\Controller;
use App\Models\ClassLink;
use App\Models\Schedule;
use App\Models\Teacher;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ClassLinkController extends Controller
{
    public function index(Request $request): View
    {
        $today = now('Asia/Ho_Chi_Minh')->toDateString();

        $query = ClassLink::with('teacher.user', 'student.user')
            ->whereExists(function ($q) {
                $q->selectRaw('1')
                    ->from('schedules')
                    ->whereColumn('schedules.teacher_id', 'class_links.teacher_id')
                    ->whereColumn('schedules.student_id', 'class_links.student_id');
            })
            ->addSelect([
                'has_permanent_schedule' => Schedule::selectRaw('COUNT(*) > 0')
                    ->whereColumn('teacher_id', 'class_links.teacher_id')
                    ->whereColumn('student_id', 'class_links.student_id')
                    ->where('is_temporary', false),
                'has_temporary_schedule' => Schedule::selectRaw('COUNT(*) > 0')
                    ->whereColumn('teacher_id', 'class_links.teacher_id')
                    ->whereColumn('student_id', 'class_links.student_id')
                    ->where('is_temporary', true)
                    ->effectiveOn($today),
            ]);

        if ($request->filled('teacher_id')) {
            $query->where('teacher_id', $request->teacher_id);
        }
        $classLinks = $query->orderBy('teacher_id')->orderBy('student_id')->paginate(20)->withQueryString();
        $teachers   = Teacher::with('user')->orderBy('teacher_id')->get();

        return view('vice-manager.class-links.index', compact('classLinks', 'teachers'));
    }
}
