<?php

namespace Tests\Feature\Manager;

use App\Models\Schedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScheduleToggleActiveTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_can_toggle_active_off(): void
    {
        $manager = User::factory()->manager()->create();
        $schedule = Schedule::factory()->create(['is_active' => true]);

        $response = $this->actingAs($manager)
            ->patch(route('manager.schedules.toggle-active', $schedule));

        $response->assertOk();
        $response->assertJson(['is_active' => false]);
        $this->assertFalse($schedule->fresh()->is_active);
    }

    public function test_manager_can_toggle_active_on(): void
    {
        $manager = User::factory()->manager()->create();
        $schedule = Schedule::factory()->create(['is_active' => false]);

        $response = $this->actingAs($manager)
            ->patch(route('manager.schedules.toggle-active', $schedule));

        $response->assertOk();
        $response->assertJson(['is_active' => true]);
        $this->assertTrue($schedule->fresh()->is_active);
    }

    public function test_vice_manager_cannot_toggle_active(): void
    {
        $viceManager = User::factory()->state(['role' => 'vice-manager'])->create();
        $schedule = Schedule::factory()->create(['is_active' => true]);

        $response = $this->actingAs($viceManager)
            ->patch(route('manager.schedules.toggle-active', $schedule));

        $response->assertForbidden();
        $this->assertTrue($schedule->fresh()->is_active);
    }

    public function test_new_schedule_defaults_to_active_true(): void
    {
        $schedule = Schedule::factory()->create();

        $this->assertTrue($schedule->fresh()->is_active);
    }
}
