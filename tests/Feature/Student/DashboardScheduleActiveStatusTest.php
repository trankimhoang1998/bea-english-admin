<?php

namespace Tests\Feature\Student;

use App\Models\Schedule;
use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardScheduleActiveStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_marks_inactive_schedule_as_off(): void
    {
        $student = Student::factory()->create();
        Schedule::factory()->create([
            'student_id' => $student->id,
            'paused_from' => now()->toDateString(),
            'paused_until' => now()->addDay()->toDateString(),
        ]);

        $response = $this->actingAs($student->user)->get(route('student.dashboard'));

        $response->assertOk();
        $response->assertSee('Off');
    }

    public function test_dashboard_does_not_mark_active_schedule_as_off(): void
    {
        $student = Student::factory()->create();
        Schedule::factory()->create(['student_id' => $student->id]);

        $response = $this->actingAs($student->user)->get(route('student.dashboard'));

        $response->assertOk();
        $response->assertDontSee('Off');
    }

    public function test_dashboard_marks_temporary_schedule_with_temp_badge(): void
    {
        $student = Student::factory()->create();
        Schedule::factory()->create([
            'student_id' => $student->id,
            'is_temporary' => true,
            'expires_on' => now()->addDays(10)->toDateString(),
        ]);

        $response = $this->actingAs($student->user)->get(route('student.dashboard'));

        $response->assertOk();
        $response->assertSee('Temp');
    }

    public function test_dashboard_does_not_mark_permanent_schedule_with_temp_badge(): void
    {
        $student = Student::factory()->create();
        Schedule::factory()->create(['student_id' => $student->id]);

        $response = $this->actingAs($student->user)->get(route('student.dashboard'));

        $response->assertOk();
        $response->assertDontSee('Temp');
    }
}
