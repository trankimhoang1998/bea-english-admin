<?php

namespace Tests\Feature\Manager;

use App\Models\Schedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScheduleFormTypeFieldsTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_form_has_type_and_expiry_fields(): void
    {
        $manager = User::factory()->manager()->create();

        $response = $this->actingAs($manager)->get(route('manager.schedules.create'));

        $response->assertOk();
        $response->assertSee('name="is_temporary"', false);
        $response->assertSee('name="expires_on"', false);
    }

    public function test_edit_form_shows_temporary_type_as_read_only_with_editable_expiry(): void
    {
        $manager = User::factory()->manager()->create();
        $schedule = Schedule::factory()->create([
            'is_temporary' => true,
            'expires_on' => now()->addDays(20)->toDateString(),
        ]);

        $response = $this->actingAs($manager)->get(route('manager.schedules.edit', $schedule));

        $response->assertOk();
        $response->assertDontSee('name="is_temporary"', false);
        $response->assertSee('name="expires_on"', false);
        $response->assertSee('Temporary');
        $response->assertSee(now()->addDays(20)->toDateString());
    }

    public function test_edit_form_shows_permanent_type_as_read_only_without_expiry_field(): void
    {
        $manager = User::factory()->manager()->create();
        $schedule = Schedule::factory()->create();

        $response = $this->actingAs($manager)->get(route('manager.schedules.edit', $schedule));

        $response->assertOk();
        $response->assertDontSee('name="is_temporary"', false);
        $response->assertDontSee('name="expires_on"', false);
        $response->assertSee('Permanent');
    }
}
