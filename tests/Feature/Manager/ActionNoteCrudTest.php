<?php

namespace Tests\Feature\Manager;

use App\Enums\ActionStatus;
use App\Models\ActionNote;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ActionNoteCrudTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $override = []): array
    {
        return array_merge([
            'action_date' => '2026-12-20',
            'content' => 'Nhắc nộp học phí',
            'status' => 'pending',
        ], $override);
    }

    public function test_manager_can_add_note_to_student(): void
    {
        $manager = User::factory()->manager()->create();
        $student = Student::factory()->create();

        $this->actingAs($manager)
            ->post(route('manager.students.action-notes.store', $student), $this->payload())
            ->assertRedirect(route('manager.students.show', $student) . '#actions')
            ->assertSessionHas('success', 'Action added.');

        $this->assertDatabaseHas('action_notes', [
            'notable_type' => 'student',
            'notable_id' => $student->id,
            'content' => 'Nhắc nộp học phí',
            'status' => 'pending',
            'created_by' => $manager->id,
        ]);
    }

    public function test_manager_can_add_note_to_teacher(): void
    {
        $manager = User::factory()->manager()->create();
        $teacher = Teacher::factory()->create();

        $this->actingAs($manager)
            ->post(route('manager.teachers.action-notes.store', $teacher), $this->payload())
            ->assertRedirect(route('manager.teachers.show', $teacher) . '#actions');

        $this->assertDatabaseHas('action_notes', [
            'notable_type' => 'teacher',
            'notable_id' => $teacher->id,
            'created_by' => $manager->id,
        ]);
    }

    public function test_manager_can_update_note(): void
    {
        $manager = User::factory()->manager()->create();
        $student = Student::factory()->create();
        $note = ActionNote::factory()->create(['notable_id' => $student->id]);

        $this->actingAs($manager)
            ->put(route('manager.action-notes.update', $note), $this->payload(['status' => 'done', 'content' => 'Changed']))
            ->assertRedirect(route('manager.students.show', $student) . '#actions')
            ->assertSessionHas('success', 'Action updated.');

        $note->refresh();
        $this->assertSame('Changed', $note->content);
        $this->assertSame(ActionStatus::Done, $note->status);
    }

    public function test_manager_can_delete_note(): void
    {
        $manager = User::factory()->manager()->create();
        $teacher = Teacher::factory()->create();
        $note = ActionNote::factory()->create(['notable_type' => 'teacher', 'notable_id' => $teacher->id]);

        $this->actingAs($manager)
            ->delete(route('manager.action-notes.destroy', $note))
            ->assertRedirect(route('manager.teachers.show', $teacher) . '#actions')
            ->assertSessionHas('success', 'Action deleted.');

        $this->assertDatabaseMissing('action_notes', ['id' => $note->id]);
    }

    public function test_validation_rejects_bad_input_on_store(): void
    {
        $manager = User::factory()->manager()->create();
        $student = Student::factory()->create();

        foreach ([
            ['action_date' => ''],
            ['content' => ''],
            ['status' => 'xyz'],
        ] as $bad) {
            $field = array_key_first($bad);
            $this->actingAs($manager)
                ->post(route('manager.students.action-notes.store', $student), $this->payload($bad))
                ->assertRedirect(route('manager.students.show', $student) . '#actions')
                ->assertSessionHasErrors($field, null, 'actionNote')
                ->assertSessionMissing('editing_note_id');
        }

        $this->assertDatabaseCount('action_notes', 0);
    }

    public function test_validation_rejects_bad_input_on_update(): void
    {
        $manager = User::factory()->manager()->create();
        $student = Student::factory()->create();
        $note = ActionNote::factory()->create(['notable_id' => $student->id, 'content' => 'Original']);

        $this->actingAs($manager)
            ->put(route('manager.action-notes.update', $note), $this->payload(['content' => '', 'status' => 'xyz']))
            ->assertRedirect(route('manager.students.show', $student) . '#actions')
            ->assertSessionHasErrors(['content', 'status'], null, 'actionNote')
            ->assertSessionHas('editing_note_id', $note->id);

        $this->assertSame('Original', $note->fresh()->content);
    }

    public static function nonManagerRoles(): array
    {
        return [['vice-manager'], ['teacher'], ['student']];
    }

    #[DataProvider('nonManagerRoles')]
    public function test_non_managers_cannot_write_notes(string $role): void
    {
        $user = User::factory()->state(['role' => $role])->create();
        $student = Student::factory()->create();
        $teacher = Teacher::factory()->create();
        $note = ActionNote::factory()->create(['notable_id' => $student->id]);

        $this->actingAs($user);
        $this->post(route('manager.students.action-notes.store', $student), $this->payload())->assertForbidden();
        $this->post(route('manager.teachers.action-notes.store', $teacher), $this->payload())->assertForbidden();
        $this->put(route('manager.action-notes.update', $note), $this->payload())->assertForbidden();
        $this->delete(route('manager.action-notes.destroy', $note))->assertForbidden();

        $this->assertDatabaseCount('action_notes', 1);
    }

    public function test_deleting_student_deletes_their_notes(): void
    {
        $manager = User::factory()->manager()->create();
        $student = Student::factory()->create();
        $other = Student::factory()->create();
        ActionNote::factory()->count(2)->create(['notable_id' => $student->id]);
        ActionNote::factory()->create(['notable_id' => $other->id]);

        $this->actingAs($manager)->delete(route('manager.students.destroy', $student));

        $this->assertSame(0, ActionNote::where('notable_type', 'student')->where('notable_id', $student->id)->count());
        $this->assertSame(1, ActionNote::where('notable_id', $other->id)->count());
    }

    public function test_deleting_teacher_deletes_their_notes(): void
    {
        $manager = User::factory()->manager()->create();
        $teacher = Teacher::factory()->create();
        $other = Teacher::factory()->create();
        ActionNote::factory()->count(2)->create(['notable_type' => 'teacher', 'notable_id' => $teacher->id]);
        ActionNote::factory()->create(['notable_type' => 'teacher', 'notable_id' => $other->id]);

        $this->actingAs($manager)->delete(route('manager.teachers.destroy', $teacher));

        $this->assertSame(0, ActionNote::where('notable_type', 'teacher')->where('notable_id', $teacher->id)->count());
        $this->assertSame(1, ActionNote::where('notable_type', 'teacher')->where('notable_id', $other->id)->count());
    }

    public function test_non_iso_action_date_is_rejected(): void
    {
        $manager = User::factory()->manager()->create();
        $student = Student::factory()->create();

        // 'tomorrow' is already rejected by `date`; the others parse as dates but are not Y-m-d.
        foreach (['tomorrow', '2026/12/20', '20-12-2026', '2026-12-20 10:00:00'] as $bad) {
            $this->actingAs($manager)
                ->post(route('manager.students.action-notes.store', $student), $this->payload(['action_date' => $bad]))
                ->assertSessionHasErrors('action_date', null, 'actionNote');
        }

        $this->assertDatabaseCount('action_notes', 0);
    }
}
