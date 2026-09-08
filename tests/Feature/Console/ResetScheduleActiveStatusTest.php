<?php

namespace Tests\Feature\Console;

use App\Models\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ResetScheduleActiveStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_reactivates_all_inactive_schedules(): void
    {
        $active = Schedule::factory()->create(['is_active' => true]);
        $inactive = Schedule::factory()->create(['is_active' => false]);

        $this->artisan('schedules:reset-active')->assertExitCode(0);

        $this->assertTrue($active->fresh()->is_active);
        $this->assertTrue($inactive->fresh()->is_active);
    }
}
