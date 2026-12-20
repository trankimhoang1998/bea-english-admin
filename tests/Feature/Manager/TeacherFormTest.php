<?php

namespace Tests\Feature\Manager;

use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The teacher "Account" (username) input is gone: username follows teacher_id,
 * mirroring the student form.
 */
class TeacherFormTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $over = []): array
    {
        return array_merge([
            'name' => 'New Teacher',
            'password' => 'secret123',
            'teacher_id' => 'TEA9001',
            'experience' => '5 years',
        ], $over);
    }

    private function manager(): User
    {
        return User::factory()->manager()->create();
    }

    public function test_store_sets_username_to_teacher_id(): void
    {
        $this->actingAs($this->manager())->post(route('manager.teachers.store'), $this->payload())
            ->assertSessionHasNoErrors()->assertRedirect(route('manager.teachers.index'));

        $teacher = Teacher::where('teacher_id', 'TEA9001')->firstOrFail();
        $this->assertSame('TEA9001', $teacher->user->username);
        $this->assertSame('teacher', $teacher->user->role);
    }

    public function test_teacher_can_log_in_with_teacher_id(): void
    {
        $this->actingAs($this->manager())->post(route('manager.teachers.store'), $this->payload());
        auth()->logout();

        $this->post(route('login'), ['username' => 'TEA9001', 'password' => 'secret123']);
        $this->assertAuthenticated();
        $this->assertSame('TEA9001', auth()->user()->username);
    }

    public function test_update_keeps_username_when_teacher_id_unchanged(): void
    {
        $user = User::factory()->teacher()->create(['username' => 'legacy_teacher']);
        $teacher = Teacher::factory()->create(['user_id' => $user->id, 'teacher_id' => 'TEA9100']);

        $this->actingAs($this->manager())->put(route('manager.teachers.update', $teacher), [
            'name' => 'Renamed', 'teacher_id' => 'TEA9100', 'experience' => '3 years', 'voov_account' => '',
        ])->assertSessionHasNoErrors()->assertRedirect(route('manager.teachers.index'));

        $this->assertSame('legacy_teacher', $user->fresh()->username);
        $this->assertSame('Renamed', $user->fresh()->name);
    }

    public function test_update_syncs_username_when_teacher_id_changes(): void
    {
        $user = User::factory()->teacher()->create(['username' => 'TEA9100']);
        $teacher = Teacher::factory()->create(['user_id' => $user->id, 'teacher_id' => 'TEA9100']);

        $this->actingAs($this->manager())->put(route('manager.teachers.update', $teacher), [
            'name' => 'T', 'teacher_id' => 'TEA9200', 'experience' => '3 years', 'voov_account' => '',
        ])->assertSessionHasNoErrors()->assertRedirect(route('manager.teachers.index'));

        $this->assertSame('TEA9200', $user->fresh()->username);
        $this->assertSame('TEA9200', $teacher->fresh()->teacher_id);
    }

    public function test_update_with_own_unchanged_id_is_not_a_collision(): void
    {
        $user = User::factory()->teacher()->create(['username' => 'TEA9100']);
        $teacher = Teacher::factory()->create(['user_id' => $user->id, 'teacher_id' => 'TEA9100']);

        $this->actingAs($this->manager())->put(route('manager.teachers.update', $teacher), [
            'name' => 'T', 'teacher_id' => 'TEA9100', 'experience' => '3 years', 'voov_account' => '',
        ])->assertSessionHasNoErrors()->assertRedirect(route('manager.teachers.index'));
    }

    public function test_teacher_id_cannot_collide_with_other_username_on_store(): void
    {
        User::factory()->student()->create(['username' => 'STU500']);
        $manager = $this->manager();
        $before = User::count();

        $this->actingAs($manager)->post(route('manager.teachers.store'), $this->payload(['teacher_id' => 'STU500']))
            ->assertSessionHasErrors('teacher_id');

        $this->assertSame($before, User::count());
    }

    public function test_teacher_id_cannot_collide_with_other_username_on_update(): void
    {
        User::factory()->student()->create(['username' => 'STU500']);
        $user = User::factory()->teacher()->create(['username' => 'TEA9100']);
        $teacher = Teacher::factory()->create(['user_id' => $user->id, 'teacher_id' => 'TEA9100']);

        $this->actingAs($this->manager())->put(route('manager.teachers.update', $teacher), [
            'name' => 'T', 'teacher_id' => 'STU500', 'experience' => '3 years', 'voov_account' => '',
        ])->assertSessionHasErrors('teacher_id');

        $this->assertSame('TEA9100', $user->fresh()->username);
        $this->assertSame('TEA9100', $teacher->fresh()->teacher_id);
    }

    public function test_forms_have_no_account_field(): void
    {
        $manager = $this->manager();
        $teacher = Teacher::factory()->create();

        $this->actingAs($manager)->get(route('manager.teachers.create'))
            ->assertOk()->assertDontSee('name="username"', false)->assertSee('name="teacher_id"', false);
        $this->actingAs($manager)->get(route('manager.teachers.edit', $teacher))
            ->assertOk()->assertDontSee('name="username"', false)->assertSee('name="teacher_id"', false);
    }

    public function test_update_without_voov_field_succeeds_and_keeps_existing_voov(): void
    {
        $user = User::factory()->teacher()->create(['username' => 'TEA9100']);
        $teacher = Teacher::factory()->create([
            'user_id' => $user->id, 'teacher_id' => 'TEA9100', 'voov_account' => 'keep me',
        ]);

        $this->actingAs($this->manager())->put(route('manager.teachers.update', $teacher), [
            'name' => 'T', 'teacher_id' => 'TEA9200', 'experience' => '3 years',
        ])->assertSessionHasNoErrors()->assertRedirect(route('manager.teachers.index'));

        $teacher->refresh();
        $this->assertSame('TEA9200', $teacher->teacher_id);
        $this->assertSame('TEA9200', $user->fresh()->username);
        $this->assertSame('keep me', $teacher->voov_account);
    }
}
