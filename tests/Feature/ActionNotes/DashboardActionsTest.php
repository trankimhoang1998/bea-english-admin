<?php

namespace Tests\Feature\ActionNotes;

use App\Models\ActionNote;
use App\Models\Student;
use App\Models\Teacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Students and teachers see the action notes about themselves on their own
 * dashboard, read-only (client note: NEWEST ACTION may be seen by them).
 */
class DashboardActionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_sees_own_notes_newest_first_read_only(): void
    {
        $student = Student::factory()->create();
        $old = ActionNote::factory()->for($student, 'notable')
            ->create(['action_date' => '2026-12-01', 'content' => 'Checked homework', 'status' => 'done']);
        ActionNote::factory()->for($student, 'notable')
            ->create(['action_date' => '2026-12-10', 'content' => 'Reminder: tuition', 'status' => 'pending']);
        ActionNote::factory()->for(Student::factory(), 'notable')
            ->create(['content' => 'Other student secret']);

        $response = $this->actingAs($student->user)->get(route('student.dashboard'));

        $response->assertOk();
        $response->assertSee('Actions');
        $response->assertSeeInOrder(['10/12/2026', 'Reminder: tuition', 'Not handled', '01/12/2026', 'Checked homework', 'Done']);
        $response->assertDontSee('Other student secret');
        $response->assertDontSee('name="action_date"', false);
        $response->assertDontSee(route('manager.action-notes.update', $old), false);
        $response->assertDontSee(route('manager.action-notes.destroy', $old), false);
    }

    public function test_teacher_sees_own_notes_read_only(): void
    {
        $teacher = Teacher::factory()->create();
        $note = ActionNote::factory()->for($teacher, 'notable')
            ->create(['action_date' => '2026-12-05', 'content' => 'Quality check done', 'status' => 'in_progress']);
        ActionNote::factory()->for(Teacher::factory(), 'notable')
            ->create(['content' => 'Other teacher secret']);

        $response = $this->actingAs($teacher->user)->get(route('teacher.dashboard'));

        $response->assertOk();
        $response->assertSee('05/12/2026');
        $response->assertSee('Quality check done');
        $response->assertSee('In progress');
        $response->assertDontSee('Other teacher secret');
        $response->assertDontSee('name="action_date"', false);
        $response->assertDontSee(route('manager.action-notes.destroy', $note), false);
    }

    public function test_dashboards_show_empty_state_without_notes(): void
    {
        $student = Student::factory()->create();
        $teacher = Teacher::factory()->create();

        $this->actingAs($student->user)->get(route('student.dashboard'))->assertSee('No actions yet.');
        $this->actingAs($teacher->user)->get(route('teacher.dashboard'))->assertSee('No actions yet.');
    }
}
