<?php

namespace Tests\Feature\Teacher;

use App\Models\ClassLink;
use App\Models\Schedule;
use App\Models\Student;
use App\Models\Teacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardClassLinkTypeTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_shows_permanent_badge_for_a_student_with_only_a_permanent_schedule(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create(['teacher_id' => $teacher->id, 'student_id' => $student->id]);
        ClassLink::create(['teacher_id' => $teacher->id, 'student_id' => $student->id, 'class_id' => 'CL1']);

        $response = $this->actingAs($teacher->user)->get(route('teacher.dashboard'));

        $response->assertOk();
        $response->assertSee('Permanent');
        $response->assertDontSee('Temporary');
    }

    public function test_dashboard_shows_temporary_badge_for_a_student_with_only_a_temporary_schedule(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create([
            'teacher_id' => $teacher->id, 'student_id' => $student->id,
            'is_temporary' => true, 'expires_on' => now()->addDays(10)->toDateString(),
        ]);
        ClassLink::create(['teacher_id' => $teacher->id, 'student_id' => $student->id, 'class_id' => 'CL1']);

        $response = $this->actingAs($teacher->user)->get(route('teacher.dashboard'));

        $response->assertOk();
        $response->assertSee('Temporary');
        $response->assertDontSee('Permanent');
    }

    public function test_dashboard_does_not_show_temporary_badge_for_a_schedule_that_has_not_started_yet(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create([
            'teacher_id' => $teacher->id, 'student_id' => $student->id,
            'is_temporary' => true,
            'starts_on' => now()->addDays(10)->toDateString(),
            'expires_on' => now()->addDays(20)->toDateString(),
        ]);
        ClassLink::create(['teacher_id' => $teacher->id, 'student_id' => $student->id, 'class_id' => 'CL1']);

        $response = $this->actingAs($teacher->user)->get(route('teacher.dashboard'));

        $response->assertOk();
        $response->assertDontSee('Temporary');
        $response->assertDontSee('Permanent');
    }

    public function test_dashboard_does_not_show_temporary_badge_for_an_expired_but_undeleted_temporary_schedule(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create([
            'teacher_id' => $teacher->id, 'student_id' => $student->id,
            'is_temporary' => true, 'expires_on' => now()->subDay()->toDateString(),
        ]);
        ClassLink::create(['teacher_id' => $teacher->id, 'student_id' => $student->id, 'class_id' => 'CL1']);

        $response = $this->actingAs($teacher->user)->get(route('teacher.dashboard'));

        $response->assertOk();
        $response->assertDontSee('Temporary');
        $response->assertDontSee('Permanent');
    }
}
