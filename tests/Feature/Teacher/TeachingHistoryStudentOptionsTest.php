<?php

namespace Tests\Feature\Teacher;

use App\Models\Schedule;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\TeachingHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeachingHistoryStudentOptionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_form_shows_a_student_with_a_normal_active_schedule(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create(['teacher_id' => $teacher->id, 'student_id' => $student->id]);

        $response = $this->actingAs($teacher->user)->get(route('teacher.histories.create'));

        $response->assertOk();
        $response->assertSee($student->user->name);
    }

    public function test_create_form_hides_a_student_whose_only_schedule_has_not_started_yet(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create([
            'teacher_id' => $teacher->id, 'student_id' => $student->id,
            'is_temporary' => true,
            'starts_on' => now()->addDays(10)->toDateString(),
            'expires_on' => now()->addDays(20)->toDateString(),
        ]);

        $response = $this->actingAs($teacher->user)->get(route('teacher.histories.create'));

        $response->assertOk();
        $response->assertDontSee($student->user->name);
    }

    public function test_create_form_hides_a_student_whose_only_schedule_is_paused_today(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create([
            'teacher_id' => $teacher->id, 'student_id' => $student->id,
            'paused_from' => now()->toDateString(),
            'paused_until' => now()->addDays(9)->toDateString(),
        ]);

        $response = $this->actingAs($teacher->user)->get(route('teacher.histories.create'));

        $response->assertOk();
        $response->assertDontSee($student->user->name);
    }

    public function test_edit_form_shows_a_student_with_a_normal_active_schedule(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create(['teacher_id' => $teacher->id, 'student_id' => $student->id]);
        $history = TeachingHistory::factory()->create(['teacher_id' => $teacher->id, 'student_id' => $student->id]);

        $response = $this->actingAs($teacher->user)->get(route('teacher.histories.edit', $history));

        $response->assertOk();
        $response->assertSee($student->user->name);
    }

    public function test_edit_form_still_includes_the_records_own_student_even_if_no_longer_usable(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create([
            'teacher_id' => $teacher->id, 'student_id' => $student->id,
            'is_temporary' => true,
            'starts_on' => now()->subDays(20)->toDateString(),
            'expires_on' => now()->subDay()->toDateString(),
        ]);
        $history = TeachingHistory::factory()->create(['teacher_id' => $teacher->id, 'student_id' => $student->id]);

        $response = $this->actingAs($teacher->user)->get(route('teacher.histories.edit', $history));

        $response->assertOk();
        $response->assertSee($student->user->name);
    }

    public function test_edit_form_excludes_an_unrelated_student_whose_only_schedule_has_not_started_yet(): void
    {
        $teacher = Teacher::factory()->create();
        $editableStudent = Student::factory()->create();
        Schedule::factory()->create(['teacher_id' => $teacher->id, 'student_id' => $editableStudent->id]);
        $history = TeachingHistory::factory()->create(['teacher_id' => $teacher->id, 'student_id' => $editableStudent->id]);

        $futureStudent = Student::factory()->create();
        Schedule::factory()->create([
            'teacher_id' => $teacher->id, 'student_id' => $futureStudent->id,
            'is_temporary' => true,
            'starts_on' => now()->addDays(10)->toDateString(),
            'expires_on' => now()->addDays(20)->toDateString(),
        ]);

        $response = $this->actingAs($teacher->user)->get(route('teacher.histories.edit', $history));

        $response->assertOk();
        $response->assertDontSee($futureStudent->user->name);
    }

    public function test_index_filter_shows_a_student_from_past_teaching_history_even_if_no_longer_usable(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create([
            'teacher_id' => $teacher->id, 'student_id' => $student->id,
            'is_temporary' => true,
            'starts_on' => now()->subDays(20)->toDateString(),
            'expires_on' => now()->subDay()->toDateString(),
        ]);
        TeachingHistory::factory()->create(['teacher_id' => $teacher->id, 'student_id' => $student->id]);

        $response = $this->actingAs($teacher->user)->get(route('teacher.histories.index'));

        $response->assertOk();
        // The filter dropdown renders "Name (student_id)" — check that exact combined
        // text (not just the name) so this doesn't pass merely because the student's
        // logged history row also shows their name in the results table.
        $response->assertSee($student->user->name . ' (' . $student->student_id . ')');
    }

    public function test_index_filter_does_not_show_a_student_with_no_teaching_history_at_all(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create(['teacher_id' => $teacher->id, 'student_id' => $student->id]);
        // No TeachingHistory row created for this student.

        $response = $this->actingAs($teacher->user)->get(route('teacher.histories.index'));

        $response->assertOk();
        $response->assertDontSee($student->user->name . ' (' . $student->student_id . ')');
    }
}
