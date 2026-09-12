<?php

namespace Tests\Feature\Manager;

use App\Models\Schedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScheduleIndexPauseUiTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_shows_active_status_and_pause_control_for_a_non_paused_schedule(): void
    {
        $manager = User::factory()->manager()->create();
        Schedule::factory()->create();

        $response = $this->actingAs($manager)->get(route('manager.schedules.index'));

        $response->assertOk();
        $response->assertSee('Permanent');
        $response->assertSee('Active');
        $response->assertSee('Pause');
    }

    public function test_index_shows_paused_until_date_and_resume_control_for_a_paused_schedule(): void
    {
        $manager = User::factory()->manager()->create();
        Schedule::factory()->create([
            'paused_from' => now()->toDateString(),
            'paused_until' => now()->addDays(9)->toDateString(),
        ]);

        $response = $this->actingAs($manager)->get(route('manager.schedules.index'));

        $response->assertOk();
        $response->assertSee('Paused until ' . now()->addDays(9)->format('d/m/Y'));
        $response->assertSee('Resume now');
    }

    public function test_index_shows_temporary_badge_with_expiry_date(): void
    {
        $manager = User::factory()->manager()->create();
        Schedule::factory()->create([
            'is_temporary' => true,
            'expires_on' => now()->addDays(20)->toDateString(),
        ]);

        $response = $this->actingAs($manager)->get(route('manager.schedules.index'));

        $response->assertOk();
        $response->assertSee('Temporary');
        $response->assertSee(now()->addDays(20)->format('d/m/Y'));
    }

    public function test_index_shows_scheduled_future_pause_instead_of_plain_active(): void
    {
        $manager = User::factory()->manager()->create();
        Schedule::factory()->create([
            'paused_from' => now()->addDays(5)->toDateString(),
            'paused_until' => now()->addDays(12)->toDateString(),
        ]);

        $response = $this->actingAs($manager)->get(route('manager.schedules.index'));

        $response->assertOk();
        $response->assertSee('Active');
        $response->assertSee('Scheduled pause');
        $response->assertSee(now()->addDays(5)->format('d/m/Y'));
        $response->assertSee(now()->addDays(12)->format('d/m/Y'));
    }

    public function test_index_does_not_show_pause_control_for_a_temporary_schedule(): void
    {
        $manager = User::factory()->manager()->create();
        Schedule::factory()->create([
            'is_temporary' => true,
            'expires_on' => now()->addDays(20)->toDateString(),
        ]);

        $response = $this->actingAs($manager)->get(route('manager.schedules.index'));

        $response->assertOk();
        $response->assertSee('Temporary');
        $response->assertDontSee('Pause');
        $response->assertDontSee('Active');
    }

    public function test_index_shows_starts_on_date_for_a_temporary_schedule_that_has_not_started_yet(): void
    {
        $manager = User::factory()->manager()->create();
        Schedule::factory()->create([
            'is_temporary' => true,
            'starts_on' => now()->addDays(5)->toDateString(),
            'expires_on' => now()->addDays(20)->toDateString(),
        ]);

        $response = $this->actingAs($manager)->get(route('manager.schedules.index'));

        $response->assertOk();
        $response->assertSee('Starts');
        $response->assertSee(now()->addDays(5)->format('d/m/Y'));
    }

    public function test_index_shows_expired_temporary_schedule_as_pending_cleanup(): void
    {
        $manager = User::factory()->manager()->create();
        Schedule::factory()->create([
            'is_temporary' => true,
            'expires_on' => now()->subDay()->toDateString(),
        ]);

        $response = $this->actingAs($manager)->get(route('manager.schedules.index'));

        $response->assertOk();
        $response->assertSee('Temporary');
        $response->assertSee('Expired');
        $response->assertSee('pending cleanup');
        $response->assertDontSee('Active');
    }
}
