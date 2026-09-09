<?php

namespace Tests\Feature\ViceManager;

use App\Models\Schedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScheduleIndexStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_shows_paused_status_for_a_paused_schedule(): void
    {
        $viceManager = User::factory()->state(['role' => 'vice-manager'])->create();
        Schedule::factory()->create([
            'paused_from' => now()->toDateString(),
            'paused_until' => now()->addDays(9)->toDateString(),
        ]);

        $response = $this->actingAs($viceManager)->get(route('vice-manager.schedules.index'));

        $response->assertOk();
        $response->assertSee('Paused until ' . now()->addDays(9)->format('d/m/Y'));
    }

    public function test_index_shows_active_status_for_a_non_paused_schedule(): void
    {
        $viceManager = User::factory()->state(['role' => 'vice-manager'])->create();
        Schedule::factory()->create();

        $response = $this->actingAs($viceManager)->get(route('vice-manager.schedules.index'));

        $response->assertOk();
        $response->assertSee('Active');
    }

    public function test_index_shows_temporary_badge_with_expiry_date(): void
    {
        $viceManager = User::factory()->state(['role' => 'vice-manager'])->create();
        Schedule::factory()->create([
            'is_temporary' => true,
            'expires_on' => now()->addDays(20)->toDateString(),
        ]);

        $response = $this->actingAs($viceManager)->get(route('vice-manager.schedules.index'));

        $response->assertOk();
        $response->assertSee('Temporary');
        $response->assertSee(now()->addDays(20)->format('d/m/Y'));
    }

    public function test_index_does_not_show_active_label_for_a_temporary_schedule(): void
    {
        $viceManager = User::factory()->state(['role' => 'vice-manager'])->create();
        Schedule::factory()->create([
            'is_temporary' => true,
            'expires_on' => now()->addDays(20)->toDateString(),
        ]);

        $response = $this->actingAs($viceManager)->get(route('vice-manager.schedules.index'));

        $response->assertOk();
        $response->assertDontSee('Active');
    }
}
