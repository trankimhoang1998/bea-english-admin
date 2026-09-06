<?php

namespace Tests\Feature\Manager;

use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeacherShowP2tToggleTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_can_toggle_show_p2t_on(): void
    {
        $manager = User::factory()->manager()->create();
        $teacher = Teacher::factory()->create(['show_p2t' => false]);

        $response = $this->actingAs($manager)
            ->patch(route('manager.teachers.toggle-show-p2t', $teacher));

        $response->assertOk();
        $response->assertJson(['show_p2t' => true]);
        $this->assertTrue($teacher->fresh()->show_p2t);
    }

    public function test_manager_can_toggle_show_p2t_off(): void
    {
        $manager = User::factory()->manager()->create();
        $teacher = Teacher::factory()->create(['show_p2t' => true]);

        $response = $this->actingAs($manager)
            ->patch(route('manager.teachers.toggle-show-p2t', $teacher));

        $response->assertOk();
        $response->assertJson(['show_p2t' => false]);
        $this->assertFalse($teacher->fresh()->show_p2t);
    }

    public function test_vice_manager_cannot_toggle_show_p2t(): void
    {
        $viceManager = User::factory()->state(['role' => 'vice-manager'])->create();
        $teacher = Teacher::factory()->create(['show_p2t' => false]);

        $response = $this->actingAs($viceManager)
            ->patch(route('manager.teachers.toggle-show-p2t', $teacher));

        $response->assertForbidden();
        $this->assertFalse($teacher->fresh()->show_p2t);
    }

    public function test_new_teacher_defaults_to_show_p2t_false(): void
    {
        $teacher = Teacher::factory()->create();

        $this->assertFalse($teacher->fresh()->show_p2t);
    }
}
