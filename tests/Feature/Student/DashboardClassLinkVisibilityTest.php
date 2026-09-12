<?php

namespace Tests\Feature\Student;

use App\Models\ClassLink;
use App\Models\Schedule;
use App\Models\Student;
use App\Models\Teacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardClassLinkVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_shows_the_class_link_for_a_normal_active_schedule(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create(['teacher_id' => $teacher->id, 'student_id' => $student->id]);
        ClassLink::create([
            'teacher_id' => $teacher->id, 'student_id' => $student->id,
            'class_id' => 'CL-ACTIVE', 'class_link' => 'https://example.com/active-room',
        ]);

        $response = $this->actingAs($student->user)->get(route('student.dashboard'));

        $response->assertOk();
        $response->assertSee('CL-ACTIVE');
    }

    public function test_dashboard_hides_the_class_link_for_a_temporary_schedule_that_has_not_started_yet(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create([
            'teacher_id' => $teacher->id, 'student_id' => $student->id,
            'is_temporary' => true,
            'starts_on' => now()->addDays(10)->toDateString(),
            'expires_on' => now()->addDays(20)->toDateString(),
        ]);
        ClassLink::create([
            'teacher_id' => $teacher->id, 'student_id' => $student->id,
            'class_id' => 'CL-FUTURE', 'class_link' => 'https://example.com/future-room',
        ]);

        $response = $this->actingAs($student->user)->get(route('student.dashboard'));

        $response->assertOk();
        $response->assertDontSee('CL-FUTURE');
        $response->assertDontSee('https://example.com/future-room');
    }

    public function test_dashboard_hides_the_class_link_for_an_expired_but_undeleted_temporary_schedule(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create([
            'teacher_id' => $teacher->id, 'student_id' => $student->id,
            'is_temporary' => true,
            'starts_on' => now()->subDays(20)->toDateString(),
            'expires_on' => now()->subDay()->toDateString(),
        ]);
        ClassLink::create([
            'teacher_id' => $teacher->id, 'student_id' => $student->id,
            'class_id' => 'CL-EXPIRED', 'class_link' => 'https://example.com/expired-room',
        ]);

        $response = $this->actingAs($student->user)->get(route('student.dashboard'));

        $response->assertOk();
        $response->assertDontSee('CL-EXPIRED');
    }

    public function test_dashboard_hides_the_class_link_while_the_only_schedule_is_paused(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create([
            'teacher_id' => $teacher->id, 'student_id' => $student->id,
            'paused_from' => now()->toDateString(),
            'paused_until' => now()->addDays(9)->toDateString(),
        ]);
        ClassLink::create([
            'teacher_id' => $teacher->id, 'student_id' => $student->id,
            'class_id' => 'CL-PAUSED', 'class_link' => 'https://example.com/paused-room',
        ]);

        $response = $this->actingAs($student->user)->get(route('student.dashboard'));

        $response->assertOk();
        $response->assertDontSee('CL-PAUSED');
    }
}
