<?php

namespace Tests\Feature\Teacher;

use App\Models\Schedule;
use App\Models\Student;
use App\Models\Teacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClassLinkAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_can_save_a_class_link_for_a_student_with_a_normal_active_schedule(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create(['teacher_id' => $teacher->id, 'student_id' => $student->id]);

        $response = $this->actingAs($teacher->user)->post(route('teacher.class-links.store'), [
            'student_id' => $student->id,
            'class_id' => 'CL1',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('success');
    }

    public function test_teacher_cannot_save_a_class_link_for_a_student_whose_only_schedule_has_not_started_yet(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create([
            'teacher_id' => $teacher->id, 'student_id' => $student->id,
            'is_temporary' => true,
            'starts_on' => now()->addDays(10)->toDateString(),
            'expires_on' => now()->addDays(20)->toDateString(),
        ]);

        $response = $this->actingAs($teacher->user)->post(route('teacher.class-links.store'), [
            'student_id' => $student->id,
            'class_id' => 'CL1',
        ]);

        $response->assertForbidden();
        $this->assertDatabaseCount('class_links', 0);
    }

    public function test_teacher_cannot_save_a_class_link_for_a_student_whose_only_schedule_is_paused(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create([
            'teacher_id' => $teacher->id, 'student_id' => $student->id,
            'paused_from' => now()->toDateString(),
            'paused_until' => now()->addDays(9)->toDateString(),
        ]);

        $response = $this->actingAs($teacher->user)->post(route('teacher.class-links.store'), [
            'student_id' => $student->id,
            'class_id' => 'CL1',
        ]);

        $response->assertForbidden();
        $this->assertDatabaseCount('class_links', 0);
    }
}
