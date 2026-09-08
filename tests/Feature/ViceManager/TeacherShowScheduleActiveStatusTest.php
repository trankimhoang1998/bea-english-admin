<?php

namespace Tests\Feature\ViceManager;

use App\Models\Schedule;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeacherShowScheduleActiveStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_show_marks_inactive_schedule_as_off(): void
    {
        $viceManager = User::factory()->state(['role' => 'vice-manager'])->create();
        $teacher = Teacher::factory()->create();
        Schedule::factory()->create(['teacher_id' => $teacher->id, 'is_active' => false]);

        $response = $this->actingAs($viceManager)->get(route('vice-manager.teachers.show', $teacher));

        $response->assertOk();
        $response->assertSee('Off');
    }

    public function test_show_does_not_mark_active_schedule_as_off(): void
    {
        $viceManager = User::factory()->state(['role' => 'vice-manager'])->create();
        $teacher = Teacher::factory()->create();
        Schedule::factory()->create(['teacher_id' => $teacher->id, 'is_active' => true]);

        $response = $this->actingAs($viceManager)->get(route('vice-manager.teachers.show', $teacher));

        $response->assertOk();
        $response->assertDontSee('Off');
    }
}
