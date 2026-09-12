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

    public function test_is_expired_on_is_true_when_date_is_after_a_temporary_schedules_expiry(): void
    {
        $schedule = Schedule::factory()->create([
            'is_temporary' => true,
            'expires_on' => '2026-01-31',
        ]);

        $this->assertTrue($schedule->isExpiredOn('2026-02-01'));
    }

    public function test_is_expired_on_is_false_on_or_before_a_temporary_schedules_expiry(): void
    {
        $schedule = Schedule::factory()->create([
            'is_temporary' => true,
            'expires_on' => '2026-01-31',
        ]);

        $this->assertFalse($schedule->isExpiredOn('2026-01-31'));
        $this->assertFalse($schedule->isExpiredOn('2026-01-30'));
    }

    public function test_is_expired_on_is_false_for_a_permanent_schedule(): void
    {
        $schedule = Schedule::factory()->create(['is_temporary' => false]);

        $this->assertFalse($schedule->isExpiredOn('2099-01-01'));
    }

    public function test_not_expired_on_scope_excludes_temporary_schedules_expired_by_that_date(): void
    {
        $expired = Schedule::factory()->create([
            'is_temporary' => true, 'expires_on' => '2026-01-31',
        ]);
        $stillValid = Schedule::factory()->create([
            'is_temporary' => true, 'expires_on' => '2026-03-31',
        ]);
        $permanent = Schedule::factory()->create(['is_temporary' => false]);

        $ids = Schedule::notExpiredOn('2026-02-01')->pluck('id');

        $this->assertFalse($ids->contains($expired->id));
        $this->assertTrue($ids->contains($stillValid->id));
        $this->assertTrue($ids->contains($permanent->id));
    }

    public function test_is_expired_today_is_true_when_expires_on_is_in_the_past(): void
    {
        $schedule = Schedule::factory()->create([
            'is_temporary' => true,
            'expires_on' => now('Asia/Ho_Chi_Minh')->subDay()->toDateString(),
        ]);

        $this->assertTrue($schedule->isExpiredToday());
    }

    public function test_is_expired_today_is_false_when_expires_on_is_today_or_future(): void
    {
        $schedule = Schedule::factory()->create([
            'is_temporary' => true,
            'expires_on' => now('Asia/Ho_Chi_Minh')->toDateString(),
        ]);

        $this->assertFalse($schedule->isExpiredToday());
    }

    public function test_is_expired_today_is_false_for_a_permanent_schedule(): void
    {
        $schedule = Schedule::factory()->create(['is_temporary' => false]);

        $this->assertFalse($schedule->isExpiredToday());
    }

    public function test_has_not_started_yet_is_true_when_starts_on_is_in_the_future(): void
    {
        $schedule = Schedule::factory()->create([
            'is_temporary' => true,
            'starts_on' => now('Asia/Ho_Chi_Minh')->addDays(5)->toDateString(),
            'expires_on' => now('Asia/Ho_Chi_Minh')->addDays(15)->toDateString(),
        ]);

        $this->assertTrue($schedule->hasNotStartedYet());
    }

    public function test_has_not_started_yet_is_false_when_starts_on_is_today_or_past(): void
    {
        $schedule = Schedule::factory()->create([
            'is_temporary' => true,
            'starts_on' => now('Asia/Ho_Chi_Minh')->toDateString(),
            'expires_on' => now('Asia/Ho_Chi_Minh')->addDays(15)->toDateString(),
        ]);

        $this->assertFalse($schedule->hasNotStartedYet());
    }

    public function test_has_not_started_yet_is_false_for_a_permanent_schedule(): void
    {
        $schedule = Schedule::factory()->create(['is_temporary' => false]);

        $this->assertFalse($schedule->hasNotStartedYet());
    }

    public function test_started_on_scope_excludes_a_temporary_schedule_that_has_not_started_yet(): void
    {
        $notStartedYet = Schedule::factory()->create([
            'is_temporary' => true, 'starts_on' => '2026-02-01', 'expires_on' => '2026-02-28',
        ]);
        $started = Schedule::factory()->create([
            'is_temporary' => true, 'starts_on' => '2026-01-01', 'expires_on' => '2026-02-28',
        ]);
        $permanent = Schedule::factory()->create(['is_temporary' => false]);

        $ids = Schedule::startedOn('2026-01-15')->pluck('id');

        $this->assertFalse($ids->contains($notStartedYet->id));
        $this->assertTrue($ids->contains($started->id));
        $this->assertTrue($ids->contains($permanent->id));
    }

    public function test_effective_on_scope_excludes_not_yet_started_and_already_expired_temporary_schedules(): void
    {
        $notStartedYet = Schedule::factory()->create([
            'is_temporary' => true, 'starts_on' => '2026-02-01', 'expires_on' => '2026-02-28',
        ]);
        $alreadyExpired = Schedule::factory()->create([
            'is_temporary' => true, 'starts_on' => '2025-12-01', 'expires_on' => '2025-12-31',
        ]);
        $effective = Schedule::factory()->create([
            'is_temporary' => true, 'starts_on' => '2026-01-01', 'expires_on' => '2026-01-31',
        ]);
        $permanent = Schedule::factory()->create(['is_temporary' => false]);

        $ids = Schedule::effectiveOn('2026-01-15')->pluck('id');

        $this->assertFalse($ids->contains($notStartedYet->id));
        $this->assertFalse($ids->contains($alreadyExpired->id));
        $this->assertTrue($ids->contains($effective->id));
        $this->assertTrue($ids->contains($permanent->id));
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
