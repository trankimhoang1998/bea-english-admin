<?php

namespace Tests\Feature\Teacher;

use App\Models\ClassLink;
use App\Models\Schedule;
use App\Models\Student;
use App\Models\Teacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClassLinkExpiresOnTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_can_set_expires_on_when_creating_a_class_link(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create(['teacher_id' => $teacher->id, 'student_id' => $student->id]);

        $response = $this->actingAs($teacher->user)->post(route('teacher.class-links.store'), [
            'student_id' => $student->id,
            'class_id' => 'CL1',
            'class_link' => 'https://example.com/room',
            'expires_on' => '2026-12-31',
        ]);

        $response->assertRedirect();
        $link = ClassLink::sole();
        $this->assertSame('2026-12-31', $link->expires_on->toDateString());
    }

    public function test_teacher_can_update_expires_on_of_an_existing_class_link(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create(['teacher_id' => $teacher->id, 'student_id' => $student->id]);
        $link = ClassLink::create([
            'teacher_id' => $teacher->id,
            'student_id' => $student->id,
            'class_id' => 'CL1',
        ]);

        $response = $this->actingAs($teacher->user)->put(route('teacher.class-links.update', $link), [
            'class_id' => 'CL1',
            'class_link' => 'https://example.com/room',
            'expires_on' => '2026-12-31',
        ]);

        $response->assertRedirect();
        $this->assertSame('2026-12-31', $link->fresh()->expires_on->toDateString());
    }

    public function test_dashboard_shows_the_expires_on_date(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create(['teacher_id' => $teacher->id, 'student_id' => $student->id]);
        ClassLink::create([
            'teacher_id' => $teacher->id,
            'student_id' => $student->id,
            'class_id' => 'CL1',
            'expires_on' => '2026-12-31',
        ]);

        $response = $this->actingAs($teacher->user)->get(route('teacher.dashboard'));

        $response->assertOk();
        $response->assertSee('31/12/2026');
    }
}
