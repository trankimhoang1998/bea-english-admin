<?php

namespace Tests\Feature\Manager;

use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeacherIndexShowP2tColumnTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_index_renders_show_p2t_toggle(): void
    {
        $manager = User::factory()->manager()->create();
        Teacher::factory()->create();

        $response = $this->actingAs($manager)->get(route('manager.teachers.index'));

        $response->assertOk();
        $response->assertSee('Show P2T');
        $response->assertSee('toggleShowP2t', false);
    }

    public function test_vice_manager_index_renders_read_only_show_p2t_status(): void
    {
        $viceManager = User::factory()->state(['role' => 'vice-manager'])->create();
        Teacher::factory()->create(['show_p2t' => true]);

        $response = $this->actingAs($viceManager)->get(route('vice-manager.teachers.index'));

        $response->assertOk();
        $response->assertSee('Show P2T');
        $response->assertDontSee('toggleShowP2t', false);
    }
}
