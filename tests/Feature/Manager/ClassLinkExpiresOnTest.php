<?php

namespace Tests\Feature\Manager;

use App\Models\ClassLink;
use App\Models\Schedule;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClassLinkExpiresOnTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_can_set_the_expires_on_date_when_updating_a_class_link(): void
    {
        $manager = User::factory()->manager()->create();
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create(['teacher_id' => $teacher->id, 'student_id' => $student->id]);
        $link = ClassLink::create([
            'teacher_id' => $teacher->id,
            'student_id' => $student->id,
            'class_id' => 'CL1',
        ]);

        $response = $this->actingAs($manager)->put(route('manager.class-links.update', $link), [
            'class_id' => 'CL1',
            'class_link' => 'https://example.com/room',
            'expires_on' => '2026-12-31',
        ]);

        $response->assertRedirect(route('manager.class-links.index'));
        $this->assertSame('2026-12-31', $link->fresh()->expires_on->toDateString());
    }

    public function test_index_shows_the_expires_on_date(): void
    {
        $manager = User::factory()->manager()->create();
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create(['teacher_id' => $teacher->id, 'student_id' => $student->id]);
        ClassLink::create([
            'teacher_id' => $teacher->id,
            'student_id' => $student->id,
            'class_id' => 'CL1',
            'expires_on' => '2026-12-31',
        ]);

        $response = $this->actingAs($manager)->get(route('manager.class-links.index'));

        $response->assertOk();
        $response->assertSee('31/12/2026');
    }
}
