<?php

namespace App\Http\Controllers\Teacher;

use App\Http\Controllers\Controller;
use App\Models\Schedule;
use App\Models\Student;
use App\Models\TeachingHistory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class TeachingHistoryController extends Controller
{
    private function teacher()
    {
        $teacher = auth()->user()->teacher;
        abort_unless($teacher, 403);

        return $teacher;
    }

    public function dashboard(): View
    {
        $today = now('Asia/Ho_Chi_Minh')->toDateString();

        $teacher = $this->teacher()->load([
            'schedules' => fn ($q) => $q->effectiveOn($today)->with('student.user'),
            'user',
        ]);

        $days = [
            'mon' => 'Mon',
            'tue' => 'Tue',
            'wed' => 'Wed',
            'thu' => 'Thu',
            'fri' => 'Fri',
            'sat' => 'Sat',
            'sun' => 'Sun',
        ];

        $studentIds = Schedule::where('teacher_id', $teacher->id)
            ->effectiveOn($today)
            ->notPausedOn($today)
            ->distinct()
            ->pluck('student_id');
        $students = Student::whereIn('id', $studentIds)
            ->with(['user', 'classLinks' => fn($q) => $q->where('teacher_id', $teacher->id)])
            ->addSelect([
                'has_permanent_schedule' => Schedule::selectRaw('COUNT(*) > 0')
                    ->whereColumn('student_id', 'students.id')
                    ->where('teacher_id', $teacher->id)
                    ->where('is_temporary', false),
                'has_temporary_schedule' => Schedule::selectRaw('COUNT(*) > 0')
                    ->whereColumn('student_id', 'students.id')
                    ->where('teacher_id', $teacher->id)
                    ->where('is_temporary', true)
                    ->effectiveOn($today),
            ])
            ->orderBy('student_id')
            ->get();

        $p2tTotal = TeachingHistory::where('teacher_id', $teacher->id)->sum('p2t_amount');

        return view('teacher.dashboard', compact('teacher', 'days', 'students', 'p2tTotal'));
    }

    public function index(Request $request): View
    {
        $teacher = $this->teacher();

        $query = TeachingHistory::where('teacher_id', $teacher->id)->with('student.user');

        if ($request->filled('student_id')) {
            $query->where('student_id', $request->student_id);
        }
        if ($request->filled('date_from')) {
            $query->where('taught_date', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->where('taught_date', '<=', $request->date_to);
        }
        if ($request->filled('time_from')) {
            $query->where('time_from', '>=', $request->time_from);
        }
        if ($request->filled('time_to')) {
            $query->where('time_to', '<=', $request->time_to);
        }
        if ($request->filled('duration')) {
            $query->where('duration', $request->duration);
        }

        $p2tTotal  = (clone $query)->sum('p2t_amount');
        $histories = $query->orderByDesc('taught_date')->orderByDesc('time_from')->paginate(10)->withQueryString();
        $students  = Student::whereHas('teachingHistories', fn($q) => $q->where('teacher_id', $teacher->id))
            ->with('user')->get();

        return view('teacher.histories.index', compact('histories', 'students', 'p2tTotal', 'teacher'));
    }

    public function create(): View
    {
        $teacher = $this->teacher();
        $today = now('Asia/Ho_Chi_Minh')->toDateString();

        $students = Student::whereHas('schedules', fn($q) => $q->where('teacher_id', $teacher->id)
                ->effectiveOn($today)->notPausedOn($today))
            ->with('user')
            ->get();

        return view('teacher.histories.create', compact('students'));
    }

    public function store(Request $request): RedirectResponse
    {
        $teacher = $this->teacher();

        $rules = [
            'student_id'  => ['required', Rule::exists('schedules', 'student_id')->where('teacher_id', $teacher->id)],
            'taught_date' => ['required', 'date'],
            'time_from'   => ['required', 'date_format:H:i'],
            'time_to'     => ['required', 'date_format:H:i', 'after:time_from'],
            'duration'    => ['required', 'in:25,50,90'],
            'note'          => ['nullable', 'string', 'max:2000'],
            'homework_link' => ['nullable', 'url', 'max:500'],
            'video_type'    => ['required', 'in:file,link'],
        ];
        if ($request->input('video_type') === 'link') {
            $rules['video_link'] = ['required', 'url', 'max:500'];
        } else {
            $rules['video'] = ['nullable', 'file', 'mimetypes:video/mp4,video/webm,video/quicktime', 'max:512000'];
        }
        $data = $request->validate($rules);

        $hasUsableSchedule = Schedule::where('teacher_id', $teacher->id)
            ->where('student_id', $data['student_id'])
            ->effectiveOn($data['taught_date'])
            ->notPausedOn($data['taught_date'])
            ->exists();

        if (! $hasUsableSchedule) {
            return back()->withInput()->withErrors([
                'student_id' => 'This student does not have an active schedule with you on the taught date.',
            ]);
        }

        $data['teacher_id'] = $teacher->id;
        if ($error = $this->checkConflict($data)) {
            return back()->withInput()->withErrors(['time_from' => $error]);
        }

        $lessonNumber = TeachingHistory::where('student_id', $data['student_id'])->count() + 1;

        $videoPath = null;
        $videoLink = null;
        if ($request->input('video_type') === 'link') {
            $videoLink = $request->input('video_link');
        } elseif ($request->hasFile('video')) {
            $student = Student::with('user')->find($data['student_id']);
            $safeName = preg_replace('/[\/\\\\:\*\?"<>\|]/', '', $student->user->name);
            $ext = $request->file('video')->getClientOriginalExtension() ?: 'mp4';
            $filename = $safeName . ' (' . $student->student_id . ') - Lesson ' . str_pad($lessonNumber, 2, '0', STR_PAD_LEFT) . '.' . $ext;
            $videoPath = $request->file('video')->storeAs('videos', $filename);
        }

        $dayOfWeek = match (\Carbon\Carbon::parse($data['taught_date'])->dayOfWeekIso) {
            1 => 'mon', 2 => 'tue', 3 => 'wed', 4 => 'thu', 5 => 'fri', 6 => 'sat', 7 => 'sun',
        };

        $exactMatch = Schedule::where('teacher_id', $teacher->id)
            ->where('student_id', $data['student_id'])
            ->where('day_of_week', $dayOfWeek)
            ->whereTime('start_time', $data['time_from'] . ':00')
            ->whereTime('end_time', $data['time_to'] . ':00')
            ->notPausedOn($data['taught_date'])
            ->effectiveOn($data['taught_date'])
            ->first();

        $defaultP2t = $exactMatch
            ? $exactMatch->default_p2t_amount
            : Schedule::where('teacher_id', $teacher->id)
                ->where('student_id', $data['student_id'])
                ->notPausedOn($data['taught_date'])
                ->effectiveOn($data['taught_date'])
                ->value('default_p2t_amount');

        TeachingHistory::create([
            'teacher_id'    => $teacher->id,
            'student_id'    => $data['student_id'],
            'lesson_number' => $lessonNumber,
            'taught_date'   => $data['taught_date'],
            'time_from'     => $data['time_from'],
            'time_to'       => $data['time_to'],
            'duration'      => $data['duration'],
            'note'          => $data['note'] ?? null,
            'homework_link' => $data['homework_link'] ?? null,
            'video_path'    => $videoPath,
            'video_link'    => $videoLink,
            'p2t_amount'    => $defaultP2t,
        ]);

        return redirect()->route('teacher.histories.index')
            ->with('success', 'Teaching history saved successfully.');
    }

    public function show(TeachingHistory $history): View
    {
        if ($history->teacher_id !== $this->teacher()->id) {
            abort(403);
        }

        $history->load('student.user');

        return view('teacher.histories.show', compact('history'));
    }

    public function edit(TeachingHistory $history): View
    {
        if ($history->teacher_id !== $this->teacher()->id) {
            abort(403);
        }

        $teacher = $this->teacher();
        $today = now('Asia/Ho_Chi_Minh')->toDateString();

        $students = Student::where(function ($q) use ($teacher, $today, $history) {
                $q->whereHas('schedules', fn($sq) => $sq->where('teacher_id', $teacher->id)
                        ->effectiveOn($today)->notPausedOn($today))
                    ->orWhere('id', $history->student_id);
            })
            ->with('user')
            ->get();

        $history->load('student.user');

        return view('teacher.histories.edit', compact('history', 'students'));
    }

    public function update(Request $request, TeachingHistory $history): RedirectResponse
    {
        if ($history->teacher_id !== $this->teacher()->id) {
            abort(403);
        }

        $rules = [
            'student_id'  => ['required', Rule::exists('schedules', 'student_id')->where('teacher_id', $this->teacher()->id)],
            'taught_date' => ['required', 'date'],
            'time_from'   => ['required', 'date_format:H:i'],
            'time_to'     => ['required', 'date_format:H:i', 'after:time_from'],
            'duration'    => ['required', 'in:25,50,90'],
            'note'          => ['nullable', 'string', 'max:2000'],
            'homework_link' => ['nullable', 'url', 'max:500'],
            'video_type'    => ['required', 'in:file,link'],
        ];
        if ($request->input('video_type') === 'link') {
            $rules['video_link'] = ['required', 'url', 'max:500'];
        } else {
            $rules['video'] = ['nullable', 'file', 'mimetypes:video/mp4,video/webm,video/quicktime', 'max:512000'];
        }
        $data = $request->validate($rules);

        $hasUsableSchedule = Schedule::where('teacher_id', $history->teacher_id)
            ->where('student_id', $data['student_id'])
            ->effectiveOn($data['taught_date'])
            ->notPausedOn($data['taught_date'])
            ->exists();

        if (! $hasUsableSchedule) {
            return back()->withInput()->withErrors([
                'student_id' => 'This student does not have an active schedule with you on the taught date.',
            ]);
        }

        $data['teacher_id'] = $history->teacher_id;
        if ($error = $this->checkConflict($data, $history->id)) {
            return back()->withInput()->withErrors(['time_from' => $error]);
        }

        $videoPath = $history->video_path;
        $videoLink = $history->video_link;
        if ($request->input('video_type') === 'link') {
            if ($videoPath) {
                Storage::disk('local')->delete($videoPath);
                $videoPath = null;
            }
            $videoLink = $request->input('video_link');
        } elseif ($request->hasFile('video')) {
            if ($videoPath) {
                Storage::disk('local')->delete($videoPath);
            }
            $student = Student::with('user')->find($data['student_id']);
            $safeName = preg_replace('/[\/\\\\:\*\?"<>\|]/', '', $student->user->name);
            $ext = $request->file('video')->getClientOriginalExtension() ?: 'mp4';
            $filename = $safeName . ' (' . $student->student_id . ') - Lesson ' . str_pad($history->lesson_number, 2, '0', STR_PAD_LEFT) . '.' . $ext;
            $videoPath = $request->file('video')->storeAs('videos', $filename);
            $videoLink = null;
        }

        $history->update([
            'student_id'  => $data['student_id'],
            'taught_date' => $data['taught_date'],
            'time_from'   => $data['time_from'],
            'time_to'     => $data['time_to'],
            'duration'    => $data['duration'],
            'note'          => $data['note'] ?? null,
            'homework_link' => $data['homework_link'] ?? null,
            'video_path'    => $videoPath,
            'video_link'    => $videoLink,
        ]);

        return redirect()->route('teacher.histories.index')
            ->with('success', 'Teaching history updated successfully.');
    }

    public function streamVideo(TeachingHistory $history)
    {
        if ($history->teacher_id !== $this->teacher()->id) {
            abort(403);
        }

        if (!$history->video_path) {
            abort(404);
        }

        return Storage::disk('local')->response($history->video_path);
    }

    public function downloadVideo(TeachingHistory $history)
    {
        if ($history->teacher_id !== $this->teacher()->id) {
            abort(403);
        }

        if (!$history->video_path) {
            abort(404);
        }

        return Storage::disk('local')->download($history->video_path, basename($history->video_path));
    }

    public function destroy(TeachingHistory $history): RedirectResponse
    {
        if ($history->teacher_id !== $this->teacher()->id) {
            abort(403);
        }

        if ($history->video_path) {
            Storage::disk('local')->delete($history->video_path);
        }

        $history->delete();

        return redirect()->route('teacher.histories.index')
            ->with('success', 'Record deleted.');
    }

    private function checkConflict(array $data, ?int $excludeId = null): ?string
    {
        $exists = TeachingHistory::where('teacher_id', $data['teacher_id'])
            ->where('taught_date', $data['taught_date'])
            ->where('time_from', '<', $data['time_to'])
            ->where('time_to', '>', $data['time_from'])
            ->when($excludeId, fn($q) => $q->where('id', '!=', $excludeId))
            ->exists();

        return $exists
            ? 'This teacher already has a teaching record that overlaps this time slot on this date.'
            : null;
    }
}
