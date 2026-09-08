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
        Schedule::factory()->create(['student_id' => $student->id, 'is_active' => false]);

        $response = $this->actingAs($student->user)->get(route('student.dashboard'));

        $response->assertOk();
        $response->assertSee('Off');
    }

    public function test_dashboard_does_not_mark_active_schedule_as_off(): void
    {
        $student = Student::factory()->create();
        Schedule::factory()->create(['student_id' => $student->id, 'is_active' => true]);

        $response = $this->actingAs($student->user)->get(route('student.dashboard'));

        $response->assertOk();
        $response->assertDontSee('Off');
    }
}
