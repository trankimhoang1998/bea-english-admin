<?php

namespace Tests\Feature\Teacher;

use App\Models\Schedule;
use App\Models\Teacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardScheduleActiveStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_marks_inactive_schedule_as_off(): void
    {
        $teacher = Teacher::factory()->create();
        Schedule::factory()->create(['teacher_id' => $teacher->id, 'is_active' => false]);

        $response = $this->actingAs($teacher->user)->get(route('teacher.dashboard'));

        $response->assertOk();
        $response->assertSee('Off');
    }

    public function test_dashboard_does_not_mark_active_schedule_as_off(): void
    {
        $teacher = Teacher::factory()->create();
        Schedule::factory()->create(['teacher_id' => $teacher->id, 'is_active' => true]);

        $response = $this->actingAs($teacher->user)->get(route('teacher.dashboard'));

        $response->assertOk();
        $response->assertDontSee('Off');
    }
}
