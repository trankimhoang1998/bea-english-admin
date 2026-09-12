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
        Schedule::factory()->create([
            'teacher_id' => $teacher->id,
            'paused_from' => now()->toDateString(),
            'paused_until' => now()->addDay()->toDateString(),
        ]);

        $response = $this->actingAs($viceManager)->get(route('vice-manager.teachers.show', $teacher));

        $response->assertOk();
        $response->assertSee('Off');
    }

    public function test_show_does_not_mark_active_schedule_as_off(): void
    {
        $viceManager = User::factory()->state(['role' => 'vice-manager'])->create();
        $teacher = Teacher::factory()->create();
        Schedule::factory()->create(['teacher_id' => $teacher->id]);

        $response = $this->actingAs($viceManager)->get(route('vice-manager.teachers.show', $teacher));

        $response->assertOk();
        $response->assertDontSee('Off');
    }

    public function test_show_marks_temporary_schedule_with_temp_badge(): void
    {
        $viceManager = User::factory()->state(['role' => 'vice-manager'])->create();
        $teacher = Teacher::factory()->create();
        Schedule::factory()->create([
            'teacher_id' => $teacher->id,
            'is_temporary' => true,
            'expires_on' => now()->addDays(10)->toDateString(),
        ]);

        $response = $this->actingAs($viceManager)->get(route('vice-manager.teachers.show', $teacher));

        $response->assertOk();
        $response->assertSee('Temp');
    }

    public function test_show_does_not_mark_permanent_schedule_with_temp_badge(): void
    {
        $viceManager = User::factory()->state(['role' => 'vice-manager'])->create();
        $teacher = Teacher::factory()->create();
        Schedule::factory()->create(['teacher_id' => $teacher->id]);

        $response = $this->actingAs($viceManager)->get(route('vice-manager.teachers.show', $teacher));

        $response->assertOk();
        $response->assertDontSee('Temp');
    }

    public function test_show_hides_an_expired_but_undeleted_temporary_schedule(): void
    {
        $viceManager = User::factory()->state(['role' => 'vice-manager'])->create();
        $teacher = Teacher::factory()->create();
        Schedule::factory()->create([
            'teacher_id' => $teacher->id,
            'is_temporary' => true,
            'expires_on' => now()->subDay()->toDateString(),
        ]);

        $response = $this->actingAs($viceManager)->get(route('vice-manager.teachers.show', $teacher));

        $response->assertOk();
        $response->assertSee('No schedule assigned yet.');
    }

    public function test_show_hides_a_temporary_schedule_that_has_not_started_yet(): void
    {
        $viceManager = User::factory()->state(['role' => 'vice-manager'])->create();
        $teacher = Teacher::factory()->create();
        Schedule::factory()->create([
            'teacher_id' => $teacher->id,
            'is_temporary' => true,
            'starts_on' => now()->addDays(10)->toDateString(),
            'expires_on' => now()->addDays(20)->toDateString(),
        ]);

        $response = $this->actingAs($viceManager)->get(route('vice-manager.teachers.show', $teacher));

        $response->assertOk();
        $response->assertSee('No schedule assigned yet.');
    }
}
