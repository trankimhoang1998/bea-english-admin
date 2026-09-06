<?php

namespace Tests\Feature\Teacher;

use App\Models\Teacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardP2tVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_hides_p2t_when_show_p2t_is_false(): void
    {
        $teacher = Teacher::factory()->create(['show_p2t' => false]);

        $response = $this->actingAs($teacher->user)->get(route('teacher.dashboard'));

        $response->assertOk();
        $response->assertDontSee('P2T');
    }

    public function test_dashboard_shows_p2t_when_show_p2t_is_true(): void
    {
        $teacher = Teacher::factory()->create(['show_p2t' => true]);

        $response = $this->actingAs($teacher->user)->get(route('teacher.dashboard'));

        $response->assertOk();
        $response->assertSee('P2T');
    }
}
