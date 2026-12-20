<?php

namespace Tests\Feature\Manager;

use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentFormTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $over = []): array
    {
        return array_merge([
            'name' => 'New Student',
            'password' => 'secret123',
            'student_id' => 'STU9001',
            'age' => 14,
            'course' => '60 lessons',
            'paid_lessons' => 20,
        ], $over);
    }

    private function manager(): User
    {
        return User::factory()->manager()->create();
    }

    public function test_store_sets_username_to_student_id(): void
    {
        $this->actingAs($this->manager())->post(route('manager.students.store'), $this->payload())
            ->assertSessionHasNoErrors();

        $student = Student::where('student_id', 'STU9001')->firstOrFail();
        $this->assertSame('STU9001', $student->user->username);
        $this->assertSame(20, $student->paid_lessons);
    }

    public function test_student_can_log_in_with_student_id(): void
    {
        $this->actingAs($this->manager())->post(route('manager.students.store'), $this->payload());
        auth()->logout();

        $this->post(route('login'), ['username' => 'STU9001', 'password' => 'secret123']);
        $this->assertAuthenticated();
        $this->assertSame('STU9001', auth()->user()->username);
    }

    public function test_update_keeps_username_when_student_id_unchanged(): void
    {
        $user = User::factory()->student()->create(['username' => 'legacy_name']);
        $student = Student::factory()->create(['user_id' => $user->id, 'student_id' => 'STU9100']);

        $this->actingAs($this->manager())->put(route('manager.students.update', $student), [
            'name' => 'Renamed', 'student_id' => 'STU9100', 'age' => 20, 'course' => 'X', 'paid_lessons' => 5,
        ])->assertSessionHasNoErrors();

        $this->assertSame('legacy_name', $user->fresh()->username);
        $this->assertSame('Renamed', $user->fresh()->name);
    }

    public function test_update_syncs_username_when_student_id_changes(): void
    {
        $user = User::factory()->student()->create(['username' => 'legacy_name']);
        $student = Student::factory()->create(['user_id' => $user->id, 'student_id' => 'STU9100']);

        $this->actingAs($this->manager())->put(route('manager.students.update', $student), [
            'name' => 'Renamed', 'student_id' => 'STU9200', 'age' => 20, 'course' => 'X',
        ])->assertSessionHasNoErrors();

        $this->assertSame('STU9200', $user->fresh()->username);
    }

    public function test_student_id_cannot_collide_with_other_username(): void
    {
        User::factory()->teacher()->create(['username' => 'TEA500']);
        $manager = $this->manager();
        $before = User::count();

        $this->actingAs($manager)->post(route('manager.students.store'), $this->payload(['student_id' => 'TEA500']))
            ->assertSessionHasErrors('student_id');

        $this->assertSame($before, User::count());
    }

    public function test_paid_lessons_validation(): void
    {
        $m = $this->manager();
        foreach ([-1, 'abc', 1.5] as $bad) {
            $this->actingAs($m)->post(route('manager.students.store'), $this->payload(['paid_lessons' => $bad]))
                ->assertSessionHasErrors('paid_lessons');
        }

        $this->actingAs($m)->post(route('manager.students.store'), $this->payload(['paid_lessons' => '']))
            ->assertSessionHasNoErrors();
        $this->assertNull(Student::where('student_id', 'STU9001')->first()->paid_lessons);

        $this->actingAs($m)->post(route('manager.students.store'), $this->payload(['student_id' => 'STU9002', 'paid_lessons' => 20]))
            ->assertSessionHasNoErrors();
        $this->assertSame(20, Student::where('student_id', 'STU9002')->first()->paid_lessons);
    }

    public function test_forms_have_no_account_field_and_have_paid_field(): void
    {
        $m = $this->manager();
        $student = Student::factory()->create();

        $this->actingAs($m)->get(route('manager.students.create'))
            ->assertOk()->assertDontSee('name="username"', false)->assertSee('name="paid_lessons"', false);
        $this->actingAs($m)->get(route('manager.students.edit', $student))
            ->assertOk()->assertDontSee('name="username"', false)->assertSee('name="paid_lessons"', false);
    }
}
