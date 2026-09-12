<?php

namespace Tests\Feature\Teacher;

use App\Models\Schedule;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\TeachingHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeachingHistoryUsableScheduleTest extends TestCase
{
    use RefreshDatabase;

    private function payload(Student $student, array $overrides = []): array
    {
        return array_merge([
            'student_id' => $student->id,
            'taught_date' => now()->toDateString(),
            'time_from' => '18:00',
            'time_to' => '18:25',
            'duration' => '25',
            'video_type' => 'link',
            'video_link' => 'https://example.com/video',
        ], $overrides);
    }

    public function test_store_allows_a_student_with_a_normal_active_schedule(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create(['teacher_id' => $teacher->id, 'student_id' => $student->id]);

        $response = $this->actingAs($teacher->user)->post(
            route('teacher.histories.store'),
            $this->payload($student)
        );

        $response->assertRedirect(route('teacher.histories.index'));
        $this->assertDatabaseCount('teaching_histories', 1);
    }

    public function test_store_rejects_a_student_whose_only_schedule_has_not_started_yet(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create([
            'teacher_id' => $teacher->id, 'student_id' => $student->id,
            'is_temporary' => true,
            'starts_on' => now()->addDays(10)->toDateString(),
            'expires_on' => now()->addDays(20)->toDateString(),
        ]);

        $response = $this->actingAs($teacher->user)->post(
            route('teacher.histories.store'),
            $this->payload($student)
        );

        $response->assertSessionHasErrors('student_id');
        $this->assertDatabaseCount('teaching_histories', 0);
    }

    public function test_store_rejects_a_student_whose_only_schedule_is_expired_but_undeleted(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create([
            'teacher_id' => $teacher->id, 'student_id' => $student->id,
            'is_temporary' => true,
            'starts_on' => now()->subDays(20)->toDateString(),
            'expires_on' => now()->subDay()->toDateString(),
        ]);

        $response = $this->actingAs($teacher->user)->post(
            route('teacher.histories.store'),
            $this->payload($student)
        );

        $response->assertSessionHasErrors('student_id');
        $this->assertDatabaseCount('teaching_histories', 0);
    }

    public function test_store_rejects_a_student_whose_only_schedule_is_paused_on_the_taught_date(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create([
            'teacher_id' => $teacher->id, 'student_id' => $student->id,
            'paused_from' => now()->toDateString(),
            'paused_until' => now()->addDays(9)->toDateString(),
        ]);

        $response = $this->actingAs($teacher->user)->post(
            route('teacher.histories.store'),
            $this->payload($student)
        );

        $response->assertSessionHasErrors('student_id');
        $this->assertDatabaseCount('teaching_histories', 0);
    }

    public function test_update_rejects_a_student_whose_only_schedule_has_not_started_yet(): void
    {
        $teacher = Teacher::factory()->create();
        $originalStudent = Student::factory()->create();
        Schedule::factory()->create(['teacher_id' => $teacher->id, 'student_id' => $originalStudent->id]);
        $history = TeachingHistory::factory()->create([
            'teacher_id' => $teacher->id,
            'student_id' => $originalStudent->id,
        ]);

        $notYetStartedStudent = Student::factory()->create();
        Schedule::factory()->create([
            'teacher_id' => $teacher->id, 'student_id' => $notYetStartedStudent->id,
            'is_temporary' => true,
            'starts_on' => now()->addDays(10)->toDateString(),
            'expires_on' => now()->addDays(20)->toDateString(),
        ]);

        $response = $this->actingAs($teacher->user)->put(
            route('teacher.histories.update', $history),
            $this->payload($notYetStartedStudent)
        );

        $response->assertSessionHasErrors('student_id');
        $this->assertSame($originalStudent->id, $history->fresh()->student_id);
    }

    public function test_update_rejects_a_student_whose_only_schedule_is_expired_but_undeleted(): void
    {
        $teacher = Teacher::factory()->create();
        $originalStudent = Student::factory()->create();
        Schedule::factory()->create(['teacher_id' => $teacher->id, 'student_id' => $originalStudent->id]);
        $history = TeachingHistory::factory()->create([
            'teacher_id' => $teacher->id,
            'student_id' => $originalStudent->id,
        ]);

        $expiredStudent = Student::factory()->create();
        Schedule::factory()->create([
            'teacher_id' => $teacher->id, 'student_id' => $expiredStudent->id,
            'is_temporary' => true,
            'starts_on' => now()->subDays(20)->toDateString(),
            'expires_on' => now()->subDay()->toDateString(),
        ]);

        $response = $this->actingAs($teacher->user)->put(
            route('teacher.histories.update', $history),
            $this->payload($expiredStudent)
        );

        $response->assertSessionHasErrors('student_id');
        $this->assertSame($originalStudent->id, $history->fresh()->student_id);
    }

    public function test_update_rejects_a_student_whose_only_schedule_is_paused_on_the_taught_date(): void
    {
        $teacher = Teacher::factory()->create();
        $originalStudent = Student::factory()->create();
        Schedule::factory()->create(['teacher_id' => $teacher->id, 'student_id' => $originalStudent->id]);
        $history = TeachingHistory::factory()->create([
            'teacher_id' => $teacher->id,
            'student_id' => $originalStudent->id,
        ]);

        $pausedStudent = Student::factory()->create();
        Schedule::factory()->create([
            'teacher_id' => $teacher->id, 'student_id' => $pausedStudent->id,
            'paused_from' => now()->toDateString(),
            'paused_until' => now()->addDays(9)->toDateString(),
        ]);

        $response = $this->actingAs($teacher->user)->put(
            route('teacher.histories.update', $history),
            $this->payload($pausedStudent)
        );

        $response->assertSessionHasErrors('student_id');
        $this->assertSame($originalStudent->id, $history->fresh()->student_id);
    }
}
