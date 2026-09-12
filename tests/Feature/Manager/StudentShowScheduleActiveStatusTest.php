<?php

namespace Tests\Feature\Manager;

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
        $manager = User::factory()->manager()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create([
            'student_id' => $student->id,
            'paused_from' => now()->toDateString(),
            'paused_until' => now()->addDay()->toDateString(),
        ]);

        $response = $this->actingAs($manager)->get(route('manager.students.show', $student));

        $response->assertOk();
        $response->assertSee('Off');
    }

    public function test_show_does_not_mark_active_schedule_as_off(): void
    {
        $manager = User::factory()->manager()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create(['student_id' => $student->id]);

        $response = $this->actingAs($manager)->get(route('manager.students.show', $student));

        $response->assertOk();
        $response->assertDontSee('Off');
    }

    public function test_show_marks_temporary_schedule_with_temp_badge(): void
    {
        $manager = User::factory()->manager()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create([
            'student_id' => $student->id,
            'is_temporary' => true,
            'expires_on' => now()->addDays(10)->toDateString(),
        ]);

        $response = $this->actingAs($manager)->get(route('manager.students.show', $student));

        $response->assertOk();
        $response->assertSee('Temp');
    }

    public function test_show_does_not_mark_permanent_schedule_with_temp_badge(): void
    {
        $manager = User::factory()->manager()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create(['student_id' => $student->id]);

        $response = $this->actingAs($manager)->get(route('manager.students.show', $student));

        $response->assertOk();
        $response->assertDontSee('Temp');
    }

    public function test_show_hides_an_expired_but_undeleted_temporary_schedule(): void
    {
        $manager = User::factory()->manager()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create([
            'student_id' => $student->id,
            'is_temporary' => true,
            'expires_on' => now()->subDay()->toDateString(),
        ]);

        $response = $this->actingAs($manager)->get(route('manager.students.show', $student));

        $response->assertOk();
        $response->assertSee('No schedule assigned yet.');
    }

    public function test_show_hides_a_temporary_schedule_that_has_not_started_yet(): void
    {
        $manager = User::factory()->manager()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create([
            'student_id' => $student->id,
            'is_temporary' => true,
            'starts_on' => now()->addDays(10)->toDateString(),
            'expires_on' => now()->addDays(20)->toDateString(),
        ]);

        $response = $this->actingAs($manager)->get(route('manager.students.show', $student));

        $response->assertOk();
        $response->assertSee('No schedule assigned yet.');
    }
}
