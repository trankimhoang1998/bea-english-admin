<?php

namespace Tests\Feature\ViceManager;

use App\Models\Schedule;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentShowScheduleActiveStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_show_marks_inactive_schedule_as_off(): void
    {
        $viceManager = User::factory()->state(['role' => 'vice-manager'])->create();
        $student = Student::factory()->create();
        Schedule::factory()->create(['student_id' => $student->id, 'is_active' => false]);

        $response = $this->actingAs($viceManager)->get(route('vice-manager.students.show', $student));

        $response->assertOk();
        $response->assertSee('Off');
    }

    public function test_show_does_not_mark_active_schedule_as_off(): void
    {
        $viceManager = User::factory()->state(['role' => 'vice-manager'])->create();
        $student = Student::factory()->create();
        Schedule::factory()->create(['student_id' => $student->id, 'is_active' => true]);

        $response = $this->actingAs($viceManager)->get(route('vice-manager.students.show', $student));

        $response->assertOk();
        $response->assertDontSee('Off');
    }
}
