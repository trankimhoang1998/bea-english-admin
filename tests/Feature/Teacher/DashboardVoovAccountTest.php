<?php

namespace Tests\Feature\Teacher;

use App\Models\Teacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardVoovAccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_shows_the_voov_account_set_by_manager(): void
    {
        $teacher = Teacher::factory()->create(['voov_account' => "Account: teacher01@voov.com\nPassword: secret123"]);

        $response = $this->actingAs($teacher->user)->get(route('teacher.dashboard'));

        $response->assertOk();
        $response->assertSee('VooV Account');
        $response->assertSee('teacher01@voov.com');
    }

    public function test_dashboard_does_not_show_voov_account_section_when_none_is_set(): void
    {
        $teacher = Teacher::factory()->create(['voov_account' => null]);

        $response = $this->actingAs($teacher->user)->get(route('teacher.dashboard'));

        $response->assertOk();
        $response->assertDontSee('VooV Account');
    }
}
