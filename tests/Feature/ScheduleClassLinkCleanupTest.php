<?php

namespace Tests\Feature;

use App\Models\ClassLink;
use App\Models\Schedule;
use App\Models\Student;
use App\Models\Teacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScheduleClassLinkCleanupTest extends TestCase
{
    use RefreshDatabase;

    public function test_deleting_a_schedule_deletes_the_class_link_when_no_other_schedule_links_the_pair(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        $schedule = Schedule::factory()->create([
            'teacher_id' => $teacher->id,
            'student_id' => $student->id,
        ]);
        $link = ClassLink::create([
            'teacher_id' => $teacher->id,
            'student_id' => $student->id,
            'class_id' => 'CL123',
            'class_link' => 'https://example.com/room',
        ]);

        $schedule->delete();

        $this->assertModelMissing($link);
    }

    public function test_deleting_a_schedule_keeps_the_class_link_when_another_schedule_still_links_the_pair(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        $scheduleToDelete = Schedule::factory()->create([
            'teacher_id' => $teacher->id,
            'student_id' => $student->id,
            'day_of_week' => 'mon',
        ]);
        Schedule::factory()->create([
            'teacher_id' => $teacher->id,
            'student_id' => $student->id,
            'day_of_week' => 'wed',
        ]);
        $link = ClassLink::create([
            'teacher_id' => $teacher->id,
            'student_id' => $student->id,
            'class_id' => 'CL123',
            'class_link' => 'https://example.com/room',
        ]);

        $scheduleToDelete->delete();

        $this->assertModelExists($link);
    }

    public function test_deleting_a_schedule_does_not_affect_an_unrelated_pairs_class_link(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        $schedule = Schedule::factory()->create([
            'teacher_id' => $teacher->id,
            'student_id' => $student->id,
        ]);

        $otherTeacher = Teacher::factory()->create();
        $otherStudent = Student::factory()->create();
        Schedule::factory()->create([
            'teacher_id' => $otherTeacher->id,
            'student_id' => $otherStudent->id,
        ]);
        $unrelatedLink = ClassLink::create([
            'teacher_id' => $otherTeacher->id,
            'student_id' => $otherStudent->id,
            'class_id' => 'CL999',
            'class_link' => 'https://example.com/other-room',
        ]);

        $schedule->delete();

        $this->assertModelExists($unrelatedLink);
    }

    public function test_process_schedule_maintenance_deletes_the_orphaned_class_link_of_an_expired_temporary_schedule(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create([
            'teacher_id' => $teacher->id,
            'student_id' => $student->id,
            'is_temporary' => true,
            'expires_on' => now('Asia/Ho_Chi_Minh')->subDay()->toDateString(),
        ]);
        $link = ClassLink::create([
            'teacher_id' => $teacher->id,
            'student_id' => $student->id,
            'class_id' => 'CL123',
            'class_link' => 'https://example.com/room',
        ]);

        $this->artisan('schedules:process-maintenance')->assertSuccessful();

        $this->assertModelMissing($link);
    }

    public function test_manager_deleting_a_schedule_deletes_the_orphaned_class_link(): void
    {
        $manager = \App\Models\User::factory()->manager()->create();
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        $schedule = Schedule::factory()->create([
            'teacher_id' => $teacher->id,
            'student_id' => $student->id,
        ]);
        $link = ClassLink::create([
            'teacher_id' => $teacher->id,
            'student_id' => $student->id,
            'class_id' => 'CL123',
            'class_link' => 'https://example.com/room',
        ]);

        $response = $this->actingAs($manager)->delete(route('manager.schedules.destroy', $schedule));

        $response->assertRedirect(route('manager.schedules.index'));
        $this->assertModelMissing($link);
    }

    public function test_editing_a_schedule_to_a_new_student_deletes_the_old_pairs_orphaned_class_link(): void
    {
        $manager = \App\Models\User::factory()->manager()->create();
        $teacher = Teacher::factory()->create();
        $oldStudent = Student::factory()->create();
        $newStudent = Student::factory()->create();
        $schedule = Schedule::factory()->create([
            'teacher_id' => $teacher->id,
            'student_id' => $oldStudent->id,
            'day_of_week' => 'mon',
            'start_time' => '18:00:00',
            'end_time' => '18:25:00',
        ]);
        $oldLink = ClassLink::create([
            'teacher_id' => $teacher->id,
            'student_id' => $oldStudent->id,
            'class_id' => 'CL-OLD',
            'class_link' => 'https://example.com/old-room',
        ]);

        $response = $this->actingAs($manager)->put(route('manager.schedules.update', $schedule), [
            'teacher_id' => $teacher->id,
            'student_id' => $newStudent->id,
            'day_of_week' => 'mon',
            'start_time' => '18:00',
            'end_time' => '18:25',
            'default_p2t_amount' => '50',
        ]);

        $response->assertRedirect(route('manager.schedules.index'));
        $this->assertModelMissing($oldLink);
    }

    public function test_editing_a_schedule_to_a_new_student_keeps_the_old_pairs_class_link_if_another_schedule_still_links_them(): void
    {
        $manager = \App\Models\User::factory()->manager()->create();
        $teacher = Teacher::factory()->create();
        $oldStudent = Student::factory()->create();
        $newStudent = Student::factory()->create();
        $schedule = Schedule::factory()->create([
            'teacher_id' => $teacher->id,
            'student_id' => $oldStudent->id,
            'day_of_week' => 'mon',
            'start_time' => '18:00:00',
            'end_time' => '18:25:00',
        ]);
        Schedule::factory()->create([
            'teacher_id' => $teacher->id,
            'student_id' => $oldStudent->id,
            'day_of_week' => 'wed',
        ]);
        $oldLink = ClassLink::create([
            'teacher_id' => $teacher->id,
            'student_id' => $oldStudent->id,
            'class_id' => 'CL-OLD',
            'class_link' => 'https://example.com/old-room',
        ]);

        $response = $this->actingAs($manager)->put(route('manager.schedules.update', $schedule), [
            'teacher_id' => $teacher->id,
            'student_id' => $newStudent->id,
            'day_of_week' => 'mon',
            'start_time' => '18:00',
            'end_time' => '18:25',
            'default_p2t_amount' => '50',
        ]);

        $response->assertRedirect(route('manager.schedules.index'));
        $this->assertModelExists($oldLink);
    }
}
