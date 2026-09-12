<?php

namespace Tests\Feature\Console;

use App\Models\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProcessScheduleMaintenanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_clears_a_pause_whose_end_date_has_passed(): void
    {
        $schedule = Schedule::factory()->create([
            'paused_from' => now()->subDays(10)->toDateString(),
            'paused_until' => now()->subDay()->toDateString(),
        ]);

        $this->artisan('schedules:process-maintenance')->assertExitCode(0);

        $fresh = $schedule->fresh();
        $this->assertNull($fresh->paused_from);
        $this->assertNull($fresh->paused_until);
    }

    public function test_leaves_a_pause_whose_end_date_is_today_or_future_untouched(): void
    {
        $schedule = Schedule::factory()->create([
            'paused_from' => now('Asia/Ho_Chi_Minh')->subDay()->toDateString(),
            'paused_until' => now('Asia/Ho_Chi_Minh')->toDateString(),
        ]);

        $this->artisan('schedules:process-maintenance')->assertExitCode(0);

        $fresh = $schedule->fresh();
        $this->assertNotNull($fresh->paused_from);
        $this->assertNotNull($fresh->paused_until);
    }

    public function test_deletes_a_temporary_schedule_whose_expiry_has_passed(): void
    {
        $schedule = Schedule::factory()->create([
            'is_temporary' => true,
            'expires_on' => now()->subDay()->toDateString(),
        ]);

        $this->artisan('schedules:process-maintenance')->assertExitCode(0);

        $this->assertModelMissing($schedule);
    }

    public function test_leaves_a_permanent_schedule_untouched(): void
    {
        $schedule = Schedule::factory()->create(['is_temporary' => false]);

        $this->artisan('schedules:process-maintenance')->assertExitCode(0);

        $this->assertModelExists($schedule);
    }

    public function test_leaves_a_not_yet_expired_temporary_schedule_untouched(): void
    {
        $schedule = Schedule::factory()->create([
            'is_temporary' => true,
            'expires_on' => now()->addDay()->toDateString(),
        ]);

        $this->artisan('schedules:process-maintenance')->assertExitCode(0);

        $this->assertModelExists($schedule);
    }

    public function test_reactivates_pause_at_vietnam_midnight_even_when_utc_is_still_previous_day(): void
    {
        // 2026-09-10 17:00 UTC = 2026-09-11 00:00 Asia/Ho_Chi_Minh (UTC+7) —
        // the exact instant the job is scheduled to fire for a pause ending 2026-09-10.
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::create(2026, 9, 10, 17, 0, 0, 'UTC'));

        try {
            $schedule = Schedule::factory()->create([
                'paused_from' => '2026-08-31',
                'paused_until' => '2026-09-10',
            ]);

            $this->artisan('schedules:process-maintenance')->assertExitCode(0);

            $fresh = $schedule->fresh();
            $this->assertNull($fresh->paused_from);
            $this->assertNull($fresh->paused_until);
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }

    public function test_resumes_the_original_when_its_temporary_substitute_expires_on_the_same_day(): void
    {
        $original = Schedule::factory()->create([
            'day_of_week' => 'mon', 'start_time' => '18:00:00', 'end_time' => '18:25:00',
            'paused_from' => now('Asia/Ho_Chi_Minh')->subDays(30)->toDateString(),
            'paused_until' => now('Asia/Ho_Chi_Minh')->subDay()->toDateString(),
        ]);
        $substitute = Schedule::factory()->create([
            'teacher_id' => $original->teacher_id,
            'student_id' => $original->student_id,
            'day_of_week' => 'mon', 'start_time' => '18:00:00', 'end_time' => '18:25:00',
            'is_temporary' => true,
            'expires_on' => now('Asia/Ho_Chi_Minh')->subDay()->toDateString(),
        ]);

        $this->artisan('schedules:process-maintenance')->assertExitCode(0);

        $this->assertModelMissing($substitute);
        $fresh = $original->fresh();
        $this->assertNull($fresh->paused_from);
        $this->assertNull($fresh->paused_until);
    }

    public function test_leaves_a_schedule_paused_when_reactivation_would_conflict(): void
    {
        $schedule = Schedule::factory()->create([
            'day_of_week' => 'mon', 'start_time' => '18:00:00', 'end_time' => '18:25:00',
            'paused_from' => now()->subDays(10)->toDateString(),
            'paused_until' => now()->subDay()->toDateString(),
        ]);
        $conflicting = Schedule::factory()->create([
            'teacher_id' => $schedule->teacher_id,
            'day_of_week' => 'mon', 'start_time' => '18:00:00', 'end_time' => '18:25:00',
        ]);

        $this->artisan('schedules:process-maintenance')->assertExitCode(0);

        $fresh = $schedule->fresh();
        $this->assertNotNull($fresh->paused_from);
        $this->assertNotNull($fresh->paused_until);
        $this->assertModelExists($conflicting);
    }
}
