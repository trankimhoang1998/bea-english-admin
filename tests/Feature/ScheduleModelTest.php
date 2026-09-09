<?php

namespace Tests\Feature;

use App\Models\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScheduleModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_is_paused_today_is_false_when_no_pause_set(): void
    {
        $schedule = Schedule::factory()->create(['paused_from' => null, 'paused_until' => null]);

        $this->assertFalse($schedule->isPausedToday());
    }

    public function test_is_paused_today_is_true_when_today_is_within_pause_window(): void
    {
        $schedule = Schedule::factory()->create([
            'paused_from' => now()->subDay()->toDateString(),
            'paused_until' => now()->addDay()->toDateString(),
        ]);

        $this->assertTrue($schedule->isPausedToday());
    }

    public function test_is_paused_today_is_false_when_pause_window_is_in_the_past(): void
    {
        $schedule = Schedule::factory()->create([
            'paused_from' => now()->subDays(10)->toDateString(),
            'paused_until' => now()->subDay()->toDateString(),
        ]);

        $this->assertFalse($schedule->isPausedToday());
    }

    public function test_is_paused_today_is_false_when_pause_window_is_in_the_future(): void
    {
        $schedule = Schedule::factory()->create([
            'paused_from' => now('Asia/Ho_Chi_Minh')->addDay()->toDateString(),
            'paused_until' => now('Asia/Ho_Chi_Minh')->addDays(10)->toDateString(),
        ]);

        $this->assertFalse($schedule->isPausedToday());
    }

    public function test_not_paused_today_scope_excludes_currently_paused_schedules(): void
    {
        $paused = Schedule::factory()->create([
            'paused_from' => now()->subDay()->toDateString(),
            'paused_until' => now()->addDay()->toDateString(),
        ]);
        $notPaused = Schedule::factory()->create(['paused_from' => null, 'paused_until' => null]);

        $ids = Schedule::notPausedToday()->pluck('id');

        $this->assertFalse($ids->contains($paused->id));
        $this->assertTrue($ids->contains($notPaused->id));
    }

    public function test_new_schedule_defaults_to_permanent_and_not_paused(): void
    {
        $schedule = Schedule::factory()->create();

        $this->assertFalse($schedule->fresh()->is_temporary);
        $this->assertNull($schedule->fresh()->expires_on);
        $this->assertFalse($schedule->fresh()->isPausedToday());
    }

    public function test_is_paused_on_is_true_when_the_given_date_is_within_the_pause_window(): void
    {
        $schedule = Schedule::factory()->create([
            'paused_from' => '2026-09-10',
            'paused_until' => '2026-09-20',
        ]);

        $this->assertTrue($schedule->isPausedOn('2026-09-15'));
        $this->assertTrue($schedule->isPausedOn('2026-09-10'));
        $this->assertTrue($schedule->isPausedOn('2026-09-20'));
    }

    public function test_is_paused_on_is_false_when_the_given_date_is_outside_the_pause_window(): void
    {
        $schedule = Schedule::factory()->create([
            'paused_from' => '2026-09-10',
            'paused_until' => '2026-09-20',
        ]);

        $this->assertFalse($schedule->isPausedOn('2026-09-09'));
        $this->assertFalse($schedule->isPausedOn('2026-09-21'));
    }

    public function test_is_paused_on_is_false_when_no_pause_set(): void
    {
        $schedule = Schedule::factory()->create(['paused_from' => null, 'paused_until' => null]);

        $this->assertFalse($schedule->isPausedOn('2026-09-15'));
    }

    public function test_not_paused_on_scope_excludes_schedules_paused_on_that_date(): void
    {
        $pausedThen = Schedule::factory()->create([
            'paused_from' => '2026-09-10', 'paused_until' => '2026-09-20',
        ]);
        $notPausedThen = Schedule::factory()->create([
            'paused_from' => '2026-01-01', 'paused_until' => '2026-01-10',
        ]);

        $ids = Schedule::notPausedOn('2026-09-15')->pluck('id');

        $this->assertFalse($ids->contains($pausedThen->id));
        $this->assertTrue($ids->contains($notPausedThen->id));
    }

    public function test_is_paused_today_uses_vietnam_timezone_not_utc(): void
    {
        // 2026-09-10 22:00 UTC = 2026-09-11 05:00 Asia/Ho_Chi_Minh — still "yesterday" in UTC.
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::create(2026, 9, 10, 22, 0, 0, 'UTC'));

        try {
            $schedule = Schedule::factory()->create([
                'paused_from' => '2026-09-11',
                'paused_until' => '2026-09-15',
            ]);

            $this->assertTrue($schedule->isPausedToday());
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }
}
