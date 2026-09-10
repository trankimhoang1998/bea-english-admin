<?php

namespace Tests\Feature\ViceManager;

use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeacherShowVoovAccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_show_displays_the_voov_account(): void
    {
        $viceManager = User::factory()->state(['role' => 'vice-manager'])->create();
        $teacher = Teacher::factory()->create(['voov_account' => "Account: teacher01@voov.com\nPassword: secret123"]);

        $response = $this->actingAs($viceManager)->get(route('vice-manager.teachers.show', $teacher));

        $response->assertOk();
        $response->assertSee('VooV Account');
        $response->assertSee('teacher01@voov.com');
    }

    public function test_show_does_not_display_voov_account_section_when_none_is_set(): void
    {
        $viceManager = User::factory()->state(['role' => 'vice-manager'])->create();
        $teacher = Teacher::factory()->create(['voov_account' => null]);

        $response = $this->actingAs($viceManager)->get(route('vice-manager.teachers.show', $teacher));

        $response->assertOk();
        $response->assertDontSee('VooV Account');
    }
}
