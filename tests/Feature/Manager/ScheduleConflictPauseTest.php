<?php

namespace Tests\Feature\Manager;

use App\Models\Schedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScheduleConflictPauseTest extends TestCase
{
    use RefreshDatabase;

    public function test_creating_an_overlapping_schedule_fails_when_original_is_not_paused(): void
    {
        $manager = User::factory()->manager()->create();
        $original = Schedule::factory()->create([
            'day_of_week' => 'mon', 'start_time' => '18:00:00', 'end_time' => '18:25:00',
        ]);

        $response = $this->actingAs($manager)->post(route('manager.schedules.store'), [
            'teacher_id' => \App\Models\Teacher::factory()->create()->id,
            'student_id' => $original->student_id,
            'day_of_week' => 'mon',
            'start_time' => '18:00',
            'end_time' => '18:25',
            'is_temporary' => '0',
        ]);

        $response->assertSessionHasErrors('start_time');
        $this->assertDatabaseCount('schedules', 1);
    }

    public function test_creating_an_overlapping_schedule_reports_the_conflicting_day_and_time(): void
    {
        $manager = User::factory()->manager()->create();
        $original = Schedule::factory()->create([
            'day_of_week' => 'mon', 'start_time' => '18:00:00', 'end_time' => '18:25:00',
        ]);

        $response = $this->actingAs($manager)->post(route('manager.schedules.store'), [
            'teacher_id' => $original->teacher_id,
            'student_id' => \App\Models\Student::factory()->create()->id,
            'day_of_week' => 'mon',
            'start_time' => '18:00',
            'end_time' => '18:25',
            'is_temporary' => '0',
        ]);

        $response->assertSessionHasErrors([
            'start_time' => "This teacher already has a schedule with {$original->student->user->name} on Monday from 18:00 to 18:25.",
        ]);
    }

    public function test_editing_a_schedule_into_conflict_reports_the_conflicting_day_and_time(): void
    {
        $manager = User::factory()->manager()->create();
        $blocking = Schedule::factory()->create([
            'day_of_week' => 'wed', 'start_time' => '20:00:00', 'end_time' => '20:25:00',
        ]);
        $editable = Schedule::factory()->create([
            'student_id' => $blocking->student_id,
            'day_of_week' => 'mon', 'start_time' => '18:00:00', 'end_time' => '18:25:00',
        ]);

        $response = $this->actingAs($manager)->put(route('manager.schedules.update', $editable), [
            'teacher_id' => $editable->teacher_id,
            'student_id' => $editable->student_id,
            'day_of_week' => 'wed',
            'start_time' => '20:00',
            'end_time' => '20:25',
            'default_p2t_amount' => '50',
        ]);

        $response->assertSessionHasErrors([
            'start_time' => "This student already has a schedule with {$blocking->teacher->user->name} on Wednesday from 20:00 to 20:25.",
        ]);
    }

    public function test_creating_an_overlapping_schedule_succeeds_when_original_is_paused_today(): void
    {
        $manager = User::factory()->manager()->create();
        $original = Schedule::factory()->create([
            'day_of_week' => 'mon', 'start_time' => '18:00:00', 'end_time' => '18:25:00',
            'paused_from' => now()->toDateString(),
            'paused_until' => now()->addDays(9)->toDateString(),
        ]);

        $response = $this->actingAs($manager)->post(route('manager.schedules.store'), [
            'teacher_id' => \App\Models\Teacher::factory()->create()->id,
            'student_id' => $original->student_id,
            'day_of_week' => 'mon',
            'start_time' => '18:00',
            'end_time' => '18:25',
            'is_temporary' => '1',
            'expires_on' => now()->addDays(9)->toDateString(),
        ]);

        $response->assertRedirect(route('manager.schedules.index'));
        $this->assertDatabaseCount('schedules', 2);
    }

    public function test_creating_an_overlapping_schedule_fails_when_original_pause_is_in_the_future(): void
    {
        $manager = User::factory()->manager()->create();
        $original = Schedule::factory()->create([
            'day_of_week' => 'mon', 'start_time' => '18:00:00', 'end_time' => '18:25:00',
            'paused_from' => now()->addDays(5)->toDateString(),
            'paused_until' => now()->addDays(9)->toDateString(),
        ]);

        $response = $this->actingAs($manager)->post(route('manager.schedules.store'), [
            'teacher_id' => \App\Models\Teacher::factory()->create()->id,
            'student_id' => $original->student_id,
            'day_of_week' => 'mon',
            'start_time' => '18:00',
            'end_time' => '18:25',
            'is_temporary' => '0',
        ]);

        $response->assertSessionHasErrors('start_time');
        $this->assertDatabaseCount('schedules', 1);
    }

    public function test_editing_a_paused_schedule_does_not_conflict_with_its_own_live_substitute(): void
    {
        $manager = User::factory()->manager()->create();
        $original = Schedule::factory()->create([
            'day_of_week' => 'mon', 'start_time' => '18:00:00', 'end_time' => '18:25:00',
            'paused_from' => now()->toDateString(),
            'paused_until' => now()->addDays(9)->toDateString(),
        ]);
        $substitute = Schedule::factory()->create([
            'student_id' => $original->student_id,
            'day_of_week' => 'mon', 'start_time' => '18:00:00', 'end_time' => '18:25:00',
            'is_temporary' => true,
            'expires_on' => now()->addDays(9)->toDateString(),
        ]);

        $response = $this->actingAs($manager)->put(route('manager.schedules.update', $original), [
            'teacher_id' => $original->teacher_id,
            'student_id' => $original->student_id,
            'day_of_week' => 'mon',
            'start_time' => '18:00',
            'end_time' => '18:25',
            'default_p2t_amount' => '50',
        ]);

        $response->assertRedirect(route('manager.schedules.index'));
        $this->assertSame(50, $original->fresh()->default_p2t_amount);
    }

    public function test_editing_a_paused_schedule_to_a_different_slot_still_checks_for_conflicts(): void
    {
        $manager = User::factory()->manager()->create();
        $paused = Schedule::factory()->create([
            'day_of_week' => 'mon', 'start_time' => '18:00:00', 'end_time' => '18:25:00',
            'paused_from' => now()->toDateString(),
            'paused_until' => now()->addDays(9)->toDateString(),
        ]);
        $unrelatedLive = Schedule::factory()->create([
            'teacher_id' => $paused->teacher_id,
            'day_of_week' => 'wed', 'start_time' => '20:00:00', 'end_time' => '20:25:00',
        ]);

        $response = $this->actingAs($manager)->put(route('manager.schedules.update', $paused), [
            'teacher_id' => $paused->teacher_id,
            'student_id' => $paused->student_id,
            'day_of_week' => 'wed',
            'start_time' => '20:00',
            'end_time' => '20:25',
            'default_p2t_amount' => '50',
        ]);

        $response->assertSessionHasErrors('start_time');
        $this->assertSame('mon', $paused->fresh()->day_of_week);
    }

    public function test_editing_a_temporary_schedules_assignment_still_checks_for_conflicts(): void
    {
        $manager = User::factory()->manager()->create();
        $temporary = Schedule::factory()->create([
            'day_of_week' => 'mon', 'start_time' => '18:00:00', 'end_time' => '18:25:00',
            'is_temporary' => true,
            'expires_on' => now()->addDays(10)->toDateString(),
        ]);
        $newTeacher = \App\Models\Teacher::factory()->create();
        $newStudent = \App\Models\Student::factory()->create();
        $blocking = Schedule::factory()->create([
            'teacher_id' => $newTeacher->id,
            'student_id' => $newStudent->id,
            'day_of_week' => 'mon', 'start_time' => '18:00:00', 'end_time' => '18:25:00',
        ]);

        $response = $this->actingAs($manager)->put(route('manager.schedules.update', $temporary), [
            'teacher_id' => $newTeacher->id,
            'student_id' => $newStudent->id,
            'day_of_week' => 'mon',
            'start_time' => '18:00',
            'end_time' => '18:25',
            'expires_on' => now()->addDays(10)->toDateString(),
        ]);

        $response->assertSessionHasErrors('start_time');
        $this->assertDatabaseCount('schedules', 2);
        $this->assertModelExists($blocking);
        $fresh = $temporary->fresh();
        $this->assertNotSame($newTeacher->id, $fresh->teacher_id);
    }

    public function test_creating_a_temporary_schedule_in_advance_does_not_conflict_when_the_original_pause_fully_covers_it(): void
    {
        $manager = User::factory()->manager()->create();
        $original = Schedule::factory()->create([
            'day_of_week' => 'mon', 'start_time' => '18:00:00', 'end_time' => '18:25:00',
            'paused_from' => now()->addDays(5)->toDateString(),
            'paused_until' => now()->addDays(15)->toDateString(),
        ]);

        $response = $this->actingAs($manager)->post(route('manager.schedules.store'), [
            'teacher_id' => \App\Models\Teacher::factory()->create()->id,
            'student_id' => $original->student_id,
            'day_of_week' => 'mon',
            'start_time' => '18:00',
            'end_time' => '18:25',
            'is_temporary' => '1',
            'starts_on' => now()->addDays(5)->toDateString(),
            'expires_on' => now()->addDays(15)->toDateString(),
        ]);

        $response->assertRedirect(route('manager.schedules.index'));
        $this->assertDatabaseCount('schedules', 2);
    }

    public function test_creating_a_temporary_schedule_in_advance_conflicts_when_it_starts_before_the_pause_begins(): void
    {
        $manager = User::factory()->manager()->create();
        $original = Schedule::factory()->create([
            'day_of_week' => 'mon', 'start_time' => '18:00:00', 'end_time' => '18:25:00',
            'paused_from' => now()->addDays(5)->toDateString(),
            'paused_until' => now()->addDays(15)->toDateString(),
        ]);

        $response = $this->actingAs($manager)->post(route('manager.schedules.store'), [
            'teacher_id' => \App\Models\Teacher::factory()->create()->id,
            'student_id' => $original->student_id,
            'day_of_week' => 'mon',
            'start_time' => '18:00',
            'end_time' => '18:25',
            'is_temporary' => '1',
            'starts_on' => now()->toDateString(),
            'expires_on' => now()->addDays(15)->toDateString(),
        ]);

        $response->assertSessionHasErrors('start_time');
        $this->assertDatabaseCount('schedules', 1);
    }

    public function test_creating_a_temporary_schedule_in_advance_conflicts_when_it_extends_past_the_pause_end(): void
    {
        $manager = User::factory()->manager()->create();
        $original = Schedule::factory()->create([
            'day_of_week' => 'mon', 'start_time' => '18:00:00', 'end_time' => '18:25:00',
            'paused_from' => now()->addDays(5)->toDateString(),
            'paused_until' => now()->addDays(15)->toDateString(),
        ]);

        $response = $this->actingAs($manager)->post(route('manager.schedules.store'), [
            'teacher_id' => \App\Models\Teacher::factory()->create()->id,
            'student_id' => $original->student_id,
            'day_of_week' => 'mon',
            'start_time' => '18:00',
            'end_time' => '18:25',
            'is_temporary' => '1',
            'starts_on' => now()->addDays(5)->toDateString(),
            'expires_on' => now()->addDays(20)->toDateString(),
        ]);

        $response->assertSessionHasErrors('start_time');
        $this->assertDatabaseCount('schedules', 1);
    }

    public function test_two_temporary_schedules_with_non_overlapping_date_ranges_do_not_conflict(): void
    {
        $manager = User::factory()->manager()->create();
        $existing = Schedule::factory()->create([
            'teacher_id' => \App\Models\Teacher::factory()->create()->id,
            'day_of_week' => 'mon', 'start_time' => '18:00:00', 'end_time' => '18:25:00',
            'is_temporary' => true,
            'starts_on' => now()->addDays(5)->toDateString(),
            'expires_on' => now()->addDays(15)->toDateString(),
        ]);

        $response = $this->actingAs($manager)->post(route('manager.schedules.store'), [
            'teacher_id' => $existing->teacher_id,
            'student_id' => \App\Models\Student::factory()->create()->id,
            'day_of_week' => 'mon',
            'start_time' => '18:00',
            'end_time' => '18:25',
            'is_temporary' => '1',
            'starts_on' => now()->addDays(20)->toDateString(),
            'expires_on' => now()->addDays(30)->toDateString(),
        ]);

        $response->assertRedirect(route('manager.schedules.index'));
        $this->assertDatabaseCount('schedules', 2);
    }

    public function test_two_temporary_schedules_with_overlapping_date_ranges_still_conflict(): void
    {
        $manager = User::factory()->manager()->create();
        $existing = Schedule::factory()->create([
            'teacher_id' => \App\Models\Teacher::factory()->create()->id,
            'day_of_week' => 'mon', 'start_time' => '18:00:00', 'end_time' => '18:25:00',
            'is_temporary' => true,
            'starts_on' => now()->addDays(5)->toDateString(),
            'expires_on' => now()->addDays(25)->toDateString(),
        ]);

        $response = $this->actingAs($manager)->post(route('manager.schedules.store'), [
            'teacher_id' => $existing->teacher_id,
            'student_id' => \App\Models\Student::factory()->create()->id,
            'day_of_week' => 'mon',
            'start_time' => '18:00',
            'end_time' => '18:25',
            'is_temporary' => '1',
            'starts_on' => now()->addDays(20)->toDateString(),
            'expires_on' => now()->addDays(30)->toDateString(),
        ]);

        $response->assertSessionHasErrors('start_time');
        $this->assertDatabaseCount('schedules', 1);
    }

    public function test_an_expired_but_undeleted_temporary_schedule_does_not_block_a_new_schedule(): void
    {
        $manager = User::factory()->manager()->create();
        $expired = Schedule::factory()->create([
            'teacher_id' => \App\Models\Teacher::factory()->create()->id,
            'day_of_week' => 'mon', 'start_time' => '18:00:00', 'end_time' => '18:25:00',
            'is_temporary' => true,
            'starts_on' => now()->subDays(20)->toDateString(),
            'expires_on' => now()->subDay()->toDateString(),
        ]);

        $response = $this->actingAs($manager)->post(route('manager.schedules.store'), [
            'teacher_id' => $expired->teacher_id,
            'student_id' => \App\Models\Student::factory()->create()->id,
            'day_of_week' => 'mon',
            'start_time' => '18:00',
            'end_time' => '18:25',
            'is_temporary' => '0',
        ]);

        $response->assertRedirect(route('manager.schedules.index'));
        $this->assertDatabaseCount('schedules', 2);
    }
}
