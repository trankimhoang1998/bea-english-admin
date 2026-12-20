<?php

namespace Tests\Feature\ActionNotes;

use App\Enums\ActionStatus;
use App\Models\ActionNote;
use App\Models\Student;
use App\Models\Teacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NewestActionTest extends TestCase
{
    use RefreshDatabase;

    private function note($owner, string $date, ActionStatus $status): ActionNote
    {
        return ActionNote::factory()->create([
            'notable_type' => $owner->getMorphClass(),
            'notable_id' => $owner->getKey(),
            'action_date' => $date,
            'status' => $status,
        ]);
    }

    public function test_latest_note_is_the_one_with_greatest_date(): void
    {
        $student = Student::factory()->create();
        $this->note($student, '2026-12-01', ActionStatus::Done);
        $this->note($student, '2026-12-10', ActionStatus::Pending);
        $this->note($student, '2026-12-05', ActionStatus::InProgress);

        $this->assertSame(ActionStatus::Pending, $student->latestActionNote->status);
    }

    public function test_same_date_tie_breaks_on_id(): void
    {
        $student = Student::factory()->create();
        $this->note($student, '2026-12-01', ActionStatus::Done);
        $this->note($student, '2026-12-01', ActionStatus::InProgress);

        $this->assertSame(ActionStatus::InProgress, $student->latestActionNote->status);
    }

    public function test_filter_matches_only_newest_note_status(): void
    {
        $a = Student::factory()->create();
        $b = Student::factory()->create();
        $this->note($a, '2026-12-01', ActionStatus::Done);
        $this->note($a, '2026-12-10', ActionStatus::Pending);
        $this->note($b, '2026-12-01', ActionStatus::Done);

        $this->assertEquals([$b->id], Student::whereNewestActionStatus('done')->pluck('id')->all());
        $this->assertEquals([$a->id], Student::whereNewestActionStatus('pending')->pluck('id')->all());
    }

    public function test_filter_none_returns_owners_without_notes(): void
    {
        $a = Student::factory()->create();
        $c = Student::factory()->create();
        $this->note($a, '2026-12-01', ActionStatus::Done);

        $this->assertEquals([$c->id], Student::whereNewestActionStatus('none')->pluck('id')->all());
    }

    public function test_invalid_status_is_ignored(): void
    {
        $a = Student::factory()->create();
        Student::factory()->create();
        $this->note($a, '2026-12-01', ActionStatus::Done);

        $this->assertSame(Student::count(), Student::whereNewestActionStatus('bogus')->count());
        $this->assertSame(Student::count(), Student::whereNewestActionStatus(null)->count());
    }

    public function test_teacher_notes_are_stored_with_morph_alias(): void
    {
        $teacher = Teacher::factory()->create();
        $this->note($teacher, '2026-12-01', ActionStatus::NotNeeded);

        $this->assertDatabaseHas('action_notes', ['notable_type' => 'teacher', 'notable_id' => $teacher->id]);
        $this->assertSame(ActionStatus::NotNeeded, $teacher->latestActionNote->status);
    }

    public function test_status_labels(): void
    {
        $this->assertSame(
            ['Done', 'In progress', 'Not handled', 'Not needed'],
            array_map(fn (ActionStatus $s) => $s->label(), ActionStatus::cases())
        );
    }
}
