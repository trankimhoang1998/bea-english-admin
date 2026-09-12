<?php

namespace Tests\Feature\Manager;

use App\Models\Schedule;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScheduleTemporaryValidationTest extends TestCase
{
    use RefreshDatabase;

    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'teacher_id' => Teacher::factory()->create()->id,
            'student_id' => Student::factory()->create()->id,
            'day_of_week' => 'tue',
            'start_time' => '19:00',
            'end_time' => '19:25',
            'is_temporary' => '0',
        ], $overrides);
    }

    public function test_temporary_schedule_requires_expires_on(): void
    {
        $manager = User::factory()->manager()->create();

        $response = $this->actingAs($manager)->post(
            route('manager.schedules.store'),
            $this->validPayload(['is_temporary' => '1'])
        );

        $response->assertSessionHasErrors('expires_on');
        $this->assertDatabaseCount('schedules', 0);
    }

    public function test_temporary_schedule_with_expires_on_is_created(): void
    {
        $manager = User::factory()->manager()->create();

        $response = $this->actingAs($manager)->post(
            route('manager.schedules.store'),
            $this->validPayload(['is_temporary' => '1', 'expires_on' => now()->addDays(14)->toDateString()])
        );

        $response->assertRedirect(route('manager.schedules.index'));
        $schedule = \App\Models\Schedule::sole();
        $this->assertTrue($schedule->is_temporary);
        $this->assertSame(now()->addDays(14)->toDateString(), $schedule->expires_on->toDateString());
    }

    public function test_temporary_schedule_rejects_a_past_expires_on(): void
    {
        $manager = User::factory()->manager()->create();

        $response = $this->actingAs($manager)->post(
            route('manager.schedules.store'),
            $this->validPayload(['is_temporary' => '1', 'expires_on' => now()->subDay()->toDateString()])
        );

        $response->assertSessionHasErrors('expires_on');
    }

    public function test_permanent_schedule_ignores_any_submitted_expires_on(): void
    {
        $manager = User::factory()->manager()->create();

        $response = $this->actingAs($manager)->post(
            route('manager.schedules.store'),
            $this->validPayload(['is_temporary' => '0', 'expires_on' => now()->addDays(14)->toDateString()])
        );

        $response->assertRedirect(route('manager.schedules.index'));
        $schedule = \App\Models\Schedule::sole();
        $this->assertFalse($schedule->is_temporary);
        $this->assertNull($schedule->expires_on);
    }

    public function test_permanent_schedule_ignores_submitted_starts_on_without_requiring_expires_on(): void
    {
        $manager = User::factory()->manager()->create();

        // Simulates a stale starts_on value left over from toggling Temporary on
        // then back to Permanent — the x-show'd field isn't cleared client-side.
        $response = $this->actingAs($manager)->post(
            route('manager.schedules.store'),
            $this->validPayload(['is_temporary' => '0', 'starts_on' => now()->addDays(5)->toDateString()])
        );

        $response->assertRedirect(route('manager.schedules.index'));
        $schedule = \App\Models\Schedule::sole();
        $this->assertFalse($schedule->is_temporary);
        $this->assertNull($schedule->starts_on);
    }

    public function test_update_ignores_any_submitted_is_temporary_value(): void
    {
        $manager = User::factory()->manager()->create();
        $schedule = Schedule::factory()->create([
            'is_temporary' => true,
            'expires_on' => now()->addDays(10)->toDateString(),
        ]);

        $response = $this->actingAs($manager)->put(route('manager.schedules.update', $schedule), [
            'teacher_id' => $schedule->teacher_id,
            'student_id' => $schedule->student_id,
            'day_of_week' => $schedule->day_of_week,
            'start_time' => substr($schedule->start_time, 0, 5),
            'end_time' => substr($schedule->end_time, 0, 5),
            'is_temporary' => '0',
            'expires_on' => now()->addDays(10)->toDateString(),
        ]);

        $response->assertRedirect(route('manager.schedules.index'));
        $fresh = $schedule->fresh();
        $this->assertTrue($fresh->is_temporary);
        $this->assertNotNull($fresh->expires_on);
    }

    public function test_update_allows_editing_expires_on_of_an_existing_temporary_schedule(): void
    {
        $manager = User::factory()->manager()->create();
        $schedule = Schedule::factory()->create([
            'is_temporary' => true,
            'expires_on' => now()->addDays(10)->toDateString(),
        ]);

        $response = $this->actingAs($manager)->put(route('manager.schedules.update', $schedule), [
            'teacher_id' => $schedule->teacher_id,
            'student_id' => $schedule->student_id,
            'day_of_week' => $schedule->day_of_week,
            'start_time' => substr($schedule->start_time, 0, 5),
            'end_time' => substr($schedule->end_time, 0, 5),
            'expires_on' => now()->addDays(30)->toDateString(),
        ]);

        $response->assertRedirect(route('manager.schedules.index'));
        $fresh = $schedule->fresh();
        $this->assertTrue($fresh->is_temporary);
        $this->assertSame(now()->addDays(30)->toDateString(), $fresh->expires_on->toDateString());
    }

    public function test_update_on_a_temporary_schedule_requires_expires_on(): void
    {
        $manager = User::factory()->manager()->create();
        $schedule = Schedule::factory()->create([
            'is_temporary' => true,
            'expires_on' => now()->addDays(10)->toDateString(),
        ]);

        $response = $this->actingAs($manager)->put(route('manager.schedules.update', $schedule), [
            'teacher_id' => $schedule->teacher_id,
            'student_id' => $schedule->student_id,
            'day_of_week' => $schedule->day_of_week,
            'start_time' => substr($schedule->start_time, 0, 5),
            'end_time' => substr($schedule->end_time, 0, 5),
        ]);

        $response->assertSessionHasErrors('expires_on');
        $this->assertNotNull($schedule->fresh()->expires_on);
    }

    public function test_update_on_a_future_starting_temporary_schedule_rejects_expires_on_before_starts_on(): void
    {
        $manager = User::factory()->manager()->create();
        $schedule = Schedule::factory()->create([
            'is_temporary' => true,
            'starts_on' => now()->addDays(10)->toDateString(),
            'expires_on' => now()->addDays(20)->toDateString(),
        ]);

        $response = $this->actingAs($manager)->put(route('manager.schedules.update', $schedule), [
            'teacher_id' => $schedule->teacher_id,
            'student_id' => $schedule->student_id,
            'day_of_week' => $schedule->day_of_week,
            'start_time' => substr($schedule->start_time, 0, 5),
            'end_time' => substr($schedule->end_time, 0, 5),
            'expires_on' => now()->addDays(5)->toDateString(),
        ]);

        $response->assertSessionHasErrors('expires_on');
        $this->assertSame(
            now()->addDays(20)->toDateString(),
            $schedule->fresh()->expires_on->toDateString()
        );
    }

    public function test_update_on_a_temporary_schedule_overwrites_teacher_and_student_directly(): void
    {
        $manager = User::factory()->manager()->create();
        $schedule = Schedule::factory()->create([
            'is_temporary' => true,
            'expires_on' => now()->addDays(10)->toDateString(),
        ]);
        $newTeacher = Teacher::factory()->create();
        $newStudent = Student::factory()->create();

        $response = $this->actingAs($manager)->put(route('manager.schedules.update', $schedule), [
            'teacher_id' => $newTeacher->id,
            'student_id' => $newStudent->id,
            'day_of_week' => $schedule->day_of_week,
            'start_time' => substr($schedule->start_time, 0, 5),
            'end_time' => substr($schedule->end_time, 0, 5),
            'expires_on' => now()->addDays(10)->toDateString(),
        ]);

        $response->assertRedirect(route('manager.schedules.index'));
        $this->assertDatabaseCount('schedules', 1);

        $fresh = $schedule->fresh();
        $this->assertSame($newTeacher->id, $fresh->teacher_id);
        $this->assertSame($newStudent->id, $fresh->student_id);
        $this->assertTrue($fresh->is_temporary);
        $this->assertFalse($fresh->isPausedToday());
    }

    public function test_update_on_a_permanent_schedule_does_not_require_expires_on(): void
    {
        $manager = User::factory()->manager()->create();
        $schedule = Schedule::factory()->create();

        $response = $this->actingAs($manager)->put(route('manager.schedules.update', $schedule), [
            'teacher_id' => $schedule->teacher_id,
            'student_id' => $schedule->student_id,
            'day_of_week' => $schedule->day_of_week,
            'start_time' => substr($schedule->start_time, 0, 5),
            'end_time' => substr($schedule->end_time, 0, 5),
            'default_p2t_amount' => '60',
        ]);

        $response->assertRedirect(route('manager.schedules.index'));
        $fresh = $schedule->fresh();
        $this->assertFalse($fresh->is_temporary);
        $this->assertNull($fresh->expires_on);
        $this->assertSame(60, $fresh->default_p2t_amount);
    }

    public function test_expires_on_rejects_vietnam_yesterday_even_though_it_equals_utc_today(): void
    {
        // 2026-09-10 22:00 UTC = 2026-09-11 05:00 Asia/Ho_Chi_Minh.
        // Vietnam's real "today" is 2026-09-11; UTC's "today" is still 2026-09-10.
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::create(2026, 9, 10, 22, 0, 0, 'UTC'));

        try {
            $manager = User::factory()->manager()->create();

            // '2026-09-10' is Vietnam-YESTERDAY, but equals UTC-today — the old
            // (buggy) code would wrongly accept this as a valid expires_on.
            $response = $this->actingAs($manager)->post(
                route('manager.schedules.store'),
                $this->validPayload(['is_temporary' => '1', 'expires_on' => '2026-09-10'])
            );

            $response->assertSessionHasErrors('expires_on');
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }
}
