<?php

namespace Tests\Feature\Manager;

use App\Models\ClassLink;
use App\Models\Schedule;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClassLinkIndexTypeTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_shows_permanent_badge_for_a_pair_with_only_a_permanent_schedule(): void
    {
        $manager = User::factory()->manager()->create();
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create(['teacher_id' => $teacher->id, 'student_id' => $student->id]);
        ClassLink::create(['teacher_id' => $teacher->id, 'student_id' => $student->id, 'class_id' => 'CL1']);

        $response = $this->actingAs($manager)->get(route('manager.class-links.index'));

        $response->assertOk();
        $response->assertSee('Permanent');
        $response->assertDontSee('Temporary');
    }

    public function test_index_shows_temporary_badge_for_a_pair_with_only_a_temporary_schedule(): void
    {
        $manager = User::factory()->manager()->create();
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create([
            'teacher_id' => $teacher->id, 'student_id' => $student->id,
            'is_temporary' => true, 'expires_on' => now()->addDays(10)->toDateString(),
        ]);
        ClassLink::create(['teacher_id' => $teacher->id, 'student_id' => $student->id, 'class_id' => 'CL1']);

        $response = $this->actingAs($manager)->get(route('manager.class-links.index'));

        $response->assertOk();
        $response->assertSee('Temporary');
        $response->assertDontSee('Permanent');
    }

    public function test_index_shows_both_badges_for_a_pair_with_both_schedule_types(): void
    {
        $manager = User::factory()->manager()->create();
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create([
            'teacher_id' => $teacher->id, 'student_id' => $student->id,
            'day_of_week' => 'mon',
        ]);
        Schedule::factory()->create([
            'teacher_id' => $teacher->id, 'student_id' => $student->id,
            'day_of_week' => 'wed',
            'is_temporary' => true, 'expires_on' => now()->addDays(10)->toDateString(),
        ]);
        ClassLink::create(['teacher_id' => $teacher->id, 'student_id' => $student->id, 'class_id' => 'CL1']);

        $response = $this->actingAs($manager)->get(route('manager.class-links.index'));

        $response->assertOk();
        $response->assertSee('Permanent');
        $response->assertSee('Temporary');
    }

    public function test_index_does_not_show_temporary_badge_for_a_schedule_that_has_not_started_yet(): void
    {
        $manager = User::factory()->manager()->create();
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create([
            'teacher_id' => $teacher->id, 'student_id' => $student->id,
            'is_temporary' => true,
            'starts_on' => now()->addDays(10)->toDateString(),
            'expires_on' => now()->addDays(20)->toDateString(),
        ]);
        ClassLink::create(['teacher_id' => $teacher->id, 'student_id' => $student->id, 'class_id' => 'CL1']);

        $response = $this->actingAs($manager)->get(route('manager.class-links.index'));

        $response->assertOk();
        $response->assertDontSee('Temporary');
        $response->assertDontSee('Permanent');
    }

    public function test_index_does_not_show_temporary_badge_for_an_expired_but_undeleted_temporary_schedule(): void
    {
        $manager = User::factory()->manager()->create();
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create([
            'teacher_id' => $teacher->id, 'student_id' => $student->id,
            'is_temporary' => true, 'expires_on' => now()->subDay()->toDateString(),
        ]);
        ClassLink::create(['teacher_id' => $teacher->id, 'student_id' => $student->id, 'class_id' => 'CL1']);

        $response = $this->actingAs($manager)->get(route('manager.class-links.index'));

        $response->assertOk();
        $response->assertDontSee('Temporary');
        $response->assertDontSee('Permanent');
    }

    public function test_index_shows_no_active_schedule_badge_when_the_only_schedule_is_expired_but_undeleted(): void
    {
        $manager = User::factory()->manager()->create();
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create([
            'teacher_id' => $teacher->id, 'student_id' => $student->id,
            'is_temporary' => true, 'expires_on' => now()->subDay()->toDateString(),
        ]);
        ClassLink::create(['teacher_id' => $teacher->id, 'student_id' => $student->id, 'class_id' => 'CL1']);

        $response = $this->actingAs($manager)->get(route('manager.class-links.index'));

        $response->assertOk();
        $response->assertSee('No active schedule');
    }

    public function test_index_does_not_show_no_active_schedule_badge_for_a_pair_with_a_live_schedule(): void
    {
        $manager = User::factory()->manager()->create();
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create(['teacher_id' => $teacher->id, 'student_id' => $student->id]);
        ClassLink::create(['teacher_id' => $teacher->id, 'student_id' => $student->id, 'class_id' => 'CL1']);

        $response = $this->actingAs($manager)->get(route('manager.class-links.index'));

        $response->assertOk();
        $response->assertDontSee('No active schedule');
    }
}
