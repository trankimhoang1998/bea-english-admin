<?php

namespace Tests\Feature\ViceManager;

use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeacherIndexVoovAccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_shows_updated_badge_when_voov_account_is_set(): void
    {
        $viceManager = User::factory()->state(['role' => 'vice-manager'])->create();
        Teacher::factory()->create(['voov_account' => 'Account: teacher01@voov.com']);

        $response = $this->actingAs($viceManager)->get(route('vice-manager.teachers.index'));

        $response->assertOk();
        $response->assertSee('Updated');
        $response->assertDontSee('teacher01@voov.com');
    }

    public function test_index_shows_not_set_badge_when_voov_account_is_empty(): void
    {
        $viceManager = User::factory()->state(['role' => 'vice-manager'])->create();
        Teacher::factory()->create(['voov_account' => null]);

        $response = $this->actingAs($viceManager)->get(route('vice-manager.teachers.index'));

        $response->assertOk();
        $response->assertSee('Not set');
    }
}
