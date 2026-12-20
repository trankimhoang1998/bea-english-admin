<?php

namespace Tests\Feature\ActionNotes;

use App\Enums\ActionStatus;
use App\Models\ActionNote;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfileActionsSectionTest extends TestCase
{
    use RefreshDatabase;

    private function note($owner, string $date, string $content = 'Some note', ActionStatus $status = ActionStatus::Pending): ActionNote
    {
        return ActionNote::factory()->create([
            'notable_type' => $owner->getMorphClass(),
            'notable_id' => $owner->getKey(),
            'action_date' => $date,
            'content' => $content,
            'status' => $status,
        ]);
    }

    private function manager(): User
    {
        return User::factory()->manager()->create();
    }

    private function viceManager(): User
    {
        return User::factory()->create(['role' => 'vice-manager']);
    }

    public function test_manager_student_profile_lists_notes_newest_first(): void
    {
        $student = Student::factory()->create();
        $this->note($student, '2026-12-01');
        $this->note($student, '2026-12-10');

        $this->actingAs($this->manager())
            ->get(route('manager.students.show', $student))
            ->assertOk()
            ->assertSee('Actions')
            ->assertSeeInOrder(['10/12/2026', '01/12/2026'])
            ->assertSee(route('manager.students.action-notes.store', $student));
    }

    public function test_manager_teacher_profile_shows_actions_section(): void
    {
        $teacher = Teacher::factory()->create();
        $this->note($teacher, '2026-12-10', 'Teacher follow-up');

        $this->actingAs($this->manager())
            ->get(route('manager.teachers.show', $teacher))
            ->assertOk()
            ->assertSee('Teacher follow-up')
            ->assertSee(route('manager.teachers.action-notes.store', $teacher));
    }

    public function test_vice_manager_profiles_show_notes_read_only(): void
    {
        $student = Student::factory()->create();
        $teacher = Teacher::factory()->create();
        $sn = $this->note($student, '2026-12-10', 'Student note');
        $tn = $this->note($teacher, '2026-12-10', 'Teacher note');
        $vm = $this->viceManager();

        $this->actingAs($vm)->get(route('vice-manager.students.show', $student))
            ->assertOk()
            ->assertSee('Student note')
            ->assertSee('Not handled')
            ->assertDontSee(route('manager.students.action-notes.store', $student))
            ->assertDontSee(route('manager.action-notes.destroy', $sn));

        $this->actingAs($vm)->get(route('vice-manager.teachers.show', $teacher))
            ->assertOk()
            ->assertSee('Teacher note')
            ->assertSee('Not handled')
            ->assertDontSee(route('manager.teachers.action-notes.store', $teacher))
            ->assertDontSee(route('manager.action-notes.destroy', $tn));
    }

    public function test_note_content_is_escaped_and_keeps_line_breaks(): void
    {
        $student = Student::factory()->create();
        $this->note($student, '2026-12-10', "<b>x</b>\nline2");

        $this->actingAs($this->manager())
            ->get(route('manager.students.show', $student))
            ->assertSee('&lt;b&gt;x&lt;/b&gt;<br />', false)
            ->assertDontSee('<b>x</b>', false);
    }

    public function test_empty_state(): void
    {
        $student = Student::factory()->create();

        $this->actingAs($this->manager())
            ->get(route('manager.students.show', $student))
            ->assertSee('No actions yet.');
    }

    public function test_add_form_date_defaults_to_vietnam_local_date(): void
    {
        $student = Student::factory()->create();

        // 2026-12-20 18:30 UTC == 2026-12-21 01:30 in Asia/Ho_Chi_Minh
        $this->travelTo(\Carbon\Carbon::parse('2026-12-20 18:30:00', 'UTC'));

        $this->actingAs($this->manager())
            ->get(route('manager.students.show', $student))
            ->assertOk()
            ->assertSee('name="action_date" required', false)
            ->assertSee('value="2026-12-21"', false)
            ->assertDontSee('value="2026-12-20"', false);
    }
}
