<?php

namespace Tests\Feature\Manager;

use App\Models\Schedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SchedulePauseTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_can_pause_a_schedule_for_a_date_range(): void
    {
        $manager = User::factory()->manager()->create();
        $schedule = Schedule::factory()->create();

        $response = $this->actingAs($manager)->patch(route('manager.schedules.pause', $schedule), [
            'paused_from' => now('Asia/Ho_Chi_Minh')->toDateString(),
            'paused_until' => now('Asia/Ho_Chi_Minh')->addDays(9)->toDateString(),
        ]);

        $response->assertOk();
        $fresh = $schedule->fresh();
        $this->assertSame(now('Asia/Ho_Chi_Minh')->toDateString(), $fresh->paused_from->toDateString());
        $this->assertSame(now('Asia/Ho_Chi_Minh')->addDays(9)->toDateString(), $fresh->paused_until->toDateString());
        $this->assertTrue($fresh->isPausedToday());
    }

    public function test_changing_pause_rejects_when_existing_temporary_would_fall_outside_new_pause_window(): void
    {
        $manager = User::factory()->manager()->create();
        $original = Schedule::factory()->create([
            'day_of_week' => 'mon', 'start_time' => '18:00:00', 'end_time' => '18:25:00',
            'paused_from' => now()->addDays(5)->toDateString(),
            'paused_until' => now()->addDays(20)->toDateString(),
        ]);
        Schedule::factory()->create([
            'student_id' => $original->student_id,
            'day_of_week' => 'mon', 'start_time' => '18:00:00', 'end_time' => '18:25:00',
            'is_temporary' => true,
            'starts_on' => now()->addDays(5)->toDateString(),
            'expires_on' => now()->addDays(20)->toDateString(),
        ]);

        // Narrowing the pause to start later than the substitute already does would
        // leave a gap where both the original and the substitute are simultaneously active.
        $response = $this->actingAs($manager)->patchJson(route('manager.schedules.pause', $original), [
            'paused_from' => now()->addDays(10)->toDateString(),
            'paused_until' => now()->addDays(20)->toDateString(),
        ]);

        $response->assertUnprocessable();
        $fresh = $original->fresh();
        $this->assertSame(now()->addDays(5)->toDateString(), $fresh->paused_from->toDateString());
        $this->assertSame(now()->addDays(20)->toDateString(), $fresh->paused_until->toDateString());
    }

    public function test_changing_pause_succeeds_when_existing_temporary_stays_within_the_new_pause_window(): void
    {
        $manager = User::factory()->manager()->create();
        $original = Schedule::factory()->create([
            'day_of_week' => 'mon', 'start_time' => '18:00:00', 'end_time' => '18:25:00',
            'paused_from' => now()->addDays(5)->toDateString(),
            'paused_until' => now()->addDays(20)->toDateString(),
        ]);
        Schedule::factory()->create([
            'student_id' => $original->student_id,
            'day_of_week' => 'mon', 'start_time' => '18:00:00', 'end_time' => '18:25:00',
            'is_temporary' => true,
            'starts_on' => now()->addDays(6)->toDateString(),
            'expires_on' => now()->addDays(15)->toDateString(),
        ]);

        // Widening the pause window still fully covers the substitute's own window.
        $response = $this->actingAs($manager)->patchJson(route('manager.schedules.pause', $original), [
            'paused_from' => now()->addDays(1)->toDateString(),
            'paused_until' => now()->addDays(25)->toDateString(),
        ]);

        $response->assertOk();
        $fresh = $original->fresh();
        $this->assertSame(now()->addDays(1)->toDateString(), $fresh->paused_from->toDateString());
        $this->assertSame(now()->addDays(25)->toDateString(), $fresh->paused_until->toDateString());
    }

    public function test_pause_rejects_until_date_before_from_date(): void
    {
        $manager = User::factory()->manager()->create();
        $schedule = Schedule::factory()->create();

        $response = $this->actingAs($manager)->patchJson(route('manager.schedules.pause', $schedule), [
            'paused_from' => now()->addDays(5)->toDateString(),
            'paused_until' => now()->addDays(1)->toDateString(),
        ]);

        $response->assertUnprocessable();
        $this->assertNull($schedule->fresh()->paused_from);
    }

    public function test_pause_rejects_a_past_start_date(): void
    {
        $manager = User::factory()->manager()->create();
        $schedule = Schedule::factory()->create();

        $response = $this->actingAs($manager)->patchJson(route('manager.schedules.pause', $schedule), [
            'paused_from' => now()->subDay()->toDateString(),
            'paused_until' => now()->addDay()->toDateString(),
        ]);

        $response->assertUnprocessable();
    }

    public function test_manager_can_resume_a_paused_schedule_early(): void
    {
        $manager = User::factory()->manager()->create();
        $schedule = Schedule::factory()->create([
            'paused_from' => now()->toDateString(),
            'paused_until' => now()->addDays(9)->toDateString(),
        ]);

        $response = $this->actingAs($manager)->patch(route('manager.schedules.resume', $schedule));

        $response->assertOk();
        $fresh = $schedule->fresh();
        $this->assertNull($fresh->paused_from);
        $this->assertNull($fresh->paused_until);
    }

    public function test_resume_rejects_when_a_live_substitute_already_occupies_the_slot(): void
    {
        $manager = User::factory()->manager()->create();
        $original = Schedule::factory()->create([
            'day_of_week' => 'mon', 'start_time' => '18:00:00', 'end_time' => '18:25:00',
            'paused_from' => now()->toDateString(),
            'paused_until' => now()->addDays(9)->toDateString(),
        ]);
        Schedule::factory()->create([
            'student_id' => $original->student_id,
            'day_of_week' => 'mon', 'start_time' => '18:00:00', 'end_time' => '18:25:00',
            'is_temporary' => true,
            'expires_on' => now()->addDays(9)->toDateString(),
        ]);

        $response = $this->actingAs($manager)->patchJson(route('manager.schedules.resume', $original));

        $response->assertUnprocessable();
        $fresh = $original->fresh();
        $this->assertNotNull($fresh->paused_from);
        $this->assertNotNull($fresh->paused_until);
    }

    public function test_pause_rejects_a_temporary_schedule(): void
    {
        $manager = User::factory()->manager()->create();
        $schedule = Schedule::factory()->create([
            'is_temporary' => true,
            'expires_on' => now()->addDays(10)->toDateString(),
        ]);

        $response = $this->actingAs($manager)->patchJson(route('manager.schedules.pause', $schedule), [
            'paused_from' => now()->toDateString(),
            'paused_until' => now()->addDays(5)->toDateString(),
        ]);

        $response->assertUnprocessable();
        $fresh = $schedule->fresh();
        $this->assertNull($fresh->paused_from);
        $this->assertNull($fresh->paused_until);
    }

    public function test_resume_rejects_a_temporary_schedule(): void
    {
        $manager = User::factory()->manager()->create();
        $schedule = Schedule::factory()->create([
            'is_temporary' => true,
            'expires_on' => now()->addDays(10)->toDateString(),
            'paused_from' => now()->toDateString(),
            'paused_until' => now()->addDays(3)->toDateString(),
        ]);

        $response = $this->actingAs($manager)->patchJson(route('manager.schedules.resume', $schedule));

        $response->assertUnprocessable();
        $fresh = $schedule->fresh();
        $this->assertNotNull($fresh->paused_from);
        $this->assertNotNull($fresh->paused_until);
    }

    public function test_vice_manager_cannot_pause_a_schedule(): void
    {
        $viceManager = User::factory()->state(['role' => 'vice-manager'])->create();
        $schedule = Schedule::factory()->create();

        $response = $this->actingAs($viceManager)->patch(route('manager.schedules.pause', $schedule), [
            'paused_from' => now()->toDateString(),
            'paused_until' => now()->addDay()->toDateString(),
        ]);

        $response->assertForbidden();
    }

    public function test_vice_manager_cannot_resume_a_schedule(): void
    {
        $viceManager = User::factory()->state(['role' => 'vice-manager'])->create();
        $schedule = Schedule::factory()->create();

        $response = $this->actingAs($viceManager)->patch(route('manager.schedules.resume', $schedule));

        $response->assertForbidden();
    }

    public function test_pause_rejects_vietnam_yesterday_even_though_it_equals_utc_today(): void
    {
        // 2026-09-10 22:00 UTC = 2026-09-11 05:00 Asia/Ho_Chi_Minh.
        // Vietnam's real "today" is 2026-09-11; UTC's "today" is still 2026-09-10.
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::create(2026, 9, 10, 22, 0, 0, 'UTC'));

        try {
            $manager = User::factory()->manager()->create();
            $schedule = Schedule::factory()->create();

            // '2026-09-10' is Vietnam-YESTERDAY (genuinely in the past for Vietnam's actual today),
            // but equals UTC-today — the old (buggy) code would wrongly accept this.
            $response = $this->actingAs($manager)->patchJson(route('manager.schedules.pause', $schedule), [
                'paused_from' => '2026-09-10',
                'paused_until' => '2026-09-15',
            ]);

            $response->assertUnprocessable();
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }
}
