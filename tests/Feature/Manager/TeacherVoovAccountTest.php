<?php

namespace Tests\Feature\Manager;

use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeacherVoovAccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_can_set_the_voov_account_when_updating_a_teacher(): void
    {
        $manager = User::factory()->manager()->create();
        $teacher = Teacher::factory()->create();

        $response = $this->actingAs($manager)->put(route('manager.teachers.update', $teacher), [
            'name'         => $teacher->user->name,
            'username'     => $teacher->user->username,
            'teacher_id'   => $teacher->teacher_id,
            'experience'   => $teacher->experience,
            'voov_account' => "Account: teacher01@voov.com\nPassword: secret123",
        ]);

        $response->assertRedirect(route('manager.teachers.index'));
        $this->assertSame("Account: teacher01@voov.com\nPassword: secret123", $teacher->fresh()->voov_account);
    }

    public function test_manager_can_clear_the_voov_account(): void
    {
        $manager = User::factory()->manager()->create();
        $teacher = Teacher::factory()->create(['voov_account' => 'old value']);

        $response = $this->actingAs($manager)->put(route('manager.teachers.update', $teacher), [
            'name'         => $teacher->user->name,
            'username'     => $teacher->user->username,
            'teacher_id'   => $teacher->teacher_id,
            'experience'   => $teacher->experience,
            'voov_account' => '',
        ]);

        $response->assertRedirect(route('manager.teachers.index'));
        $this->assertNull($teacher->fresh()->voov_account);
    }
}
