<?php

namespace Tests\Feature\Teacher;

use App\Models\Schedule;
use App\Models\Student;
use App\Models\Teacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeachingHistoryP2tLookupTest extends TestCase
{
    use RefreshDatabase;

    public function test_logging_a_session_uses_the_matching_slots_p2t_not_a_different_slots(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();

        Schedule::factory()->create([
            'teacher_id' => $teacher->id,
            'student_id' => $student->id,
            'day_of_week' => 'mon',
            'start_time' => '18:00',
            'end_time' => '18:25',
            'default_p2t_amount' => 100,
        ]);
        Schedule::factory()->create([
            'teacher_id' => $teacher->id,
            'student_id' => $student->id,
            'day_of_week' => 'tue',
            'start_time' => '19:00',
            'end_time' => '19:25',
            'default_p2t_amount' => 150,
        ]);

        // Monday 2026-09-14 is the next Monday after this session's context date.
        $mondayDate = \Carbon\Carbon::parse('2026-09-14');
        $this->assertSame(1, $mondayDate->dayOfWeekIso);

        $response = $this->actingAs($teacher->user)->post(route('teacher.histories.store'), [
            'student_id' => $student->id,
            'taught_date' => $mondayDate->toDateString(),
            'time_from' => '18:00',
            'time_to' => '18:25',
            'duration' => '25',
            'video_type' => 'link',
            'video_link' => 'https://example.com/video',
        ]);

        $response->assertRedirect(route('teacher.histories.index'));
        $history = \App\Models\TeachingHistory::sole();
        $this->assertSame(100, $history->p2t_amount);
    }

    public function test_logging_a_session_ignores_a_paused_duplicate_schedules_p2t_and_uses_the_live_ones(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();

        // A superseded duplicate: same teacher/student/day/time as the live schedule below,
        // but currently paused — must not win the P2T lookup even though it matches exactly.
        Schedule::factory()->create([
            'teacher_id' => $teacher->id,
            'student_id' => $student->id,
            'day_of_week' => 'mon',
            'start_time' => '18:00',
            'end_time' => '18:25',
            'default_p2t_amount' => 100,
            'paused_from' => now('Asia/Ho_Chi_Minh')->toDateString(),
            'paused_until' => now('Asia/Ho_Chi_Minh')->addDays(10)->toDateString(),
        ]);
        Schedule::factory()->create([
            'teacher_id' => $teacher->id,
            'student_id' => $student->id,
            'day_of_week' => 'mon',
            'start_time' => '18:00',
            'end_time' => '18:25',
            'default_p2t_amount' => 150,
            'is_temporary' => true,
            'expires_on' => now('Asia/Ho_Chi_Minh')->addDays(10)->toDateString(),
        ]);

        $mondayDate = \Carbon\Carbon::parse('2026-09-14');
        $this->assertSame(1, $mondayDate->dayOfWeekIso);

        $response = $this->actingAs($teacher->user)->post(route('teacher.histories.store'), [
            'student_id' => $student->id,
            'taught_date' => $mondayDate->toDateString(),
            'time_from' => '18:00',
            'time_to' => '18:25',
            'duration' => '25',
            'video_type' => 'link',
            'video_link' => 'https://example.com/video',
        ]);

        $response->assertRedirect(route('teacher.histories.index'));
        $history = \App\Models\TeachingHistory::sole();
        $this->assertSame(150, $history->p2t_amount);
    }

    public function test_logging_a_session_falls_back_to_any_matching_pair_when_no_exact_slot_matches(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();

        Schedule::factory()->create([
            'teacher_id' => $teacher->id,
            'student_id' => $student->id,
            'day_of_week' => 'wed',
            'start_time' => '20:00',
            'end_time' => '20:25',
            'default_p2t_amount' => 200,
        ]);

        $tuesdayDate = \Carbon\Carbon::parse('2026-09-15');
        $this->assertSame(2, $tuesdayDate->dayOfWeekIso);

        $response = $this->actingAs($teacher->user)->post(route('teacher.histories.store'), [
            'student_id' => $student->id,
            'taught_date' => $tuesdayDate->toDateString(),
            'time_from' => '17:00',
            'time_to' => '17:25',
            'duration' => '25',
            'video_type' => 'link',
            'video_link' => 'https://example.com/video',
        ]);

        $response->assertRedirect(route('teacher.histories.index'));
        $history = \App\Models\TeachingHistory::sole();
        $this->assertSame(200, $history->p2t_amount);
    }

    public function test_logging_a_session_fallback_ignores_a_paused_schedules_p2t_and_uses_the_live_ones(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();

        Schedule::factory()->create([
            'teacher_id' => $teacher->id,
            'student_id' => $student->id,
            'day_of_week' => 'wed',
            'start_time' => '20:00',
            'end_time' => '20:25',
            'default_p2t_amount' => 200,
            'paused_from' => now('Asia/Ho_Chi_Minh')->toDateString(),
            'paused_until' => now('Asia/Ho_Chi_Minh')->addDays(10)->toDateString(),
        ]);
        Schedule::factory()->create([
            'teacher_id' => $teacher->id,
            'student_id' => $student->id,
            'day_of_week' => 'thu',
            'start_time' => '19:00',
            'end_time' => '19:25',
            'default_p2t_amount' => 300,
        ]);

        // Friday matches neither slot exactly, so the lookup falls back to any
        // matching teacher/student pair.
        $fridayDate = \Carbon\Carbon::parse('2026-09-18');
        $this->assertSame(5, $fridayDate->dayOfWeekIso);

        $response = $this->actingAs($teacher->user)->post(route('teacher.histories.store'), [
            'student_id' => $student->id,
            'taught_date' => $fridayDate->toDateString(),
            'time_from' => '15:00',
            'time_to' => '15:25',
            'duration' => '25',
            'video_type' => 'link',
            'video_link' => 'https://example.com/video',
        ]);

        $response->assertRedirect(route('teacher.histories.index'));
        $history = \App\Models\TeachingHistory::sole();
        $this->assertSame(300, $history->p2t_amount);
    }

    public function test_logging_a_late_entry_still_finds_p2t_even_if_the_schedule_is_paused_as_of_today(): void
    {
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::create(2026, 9, 20, 10, 0, 0, 'Asia/Ho_Chi_Minh'));

        try {
            $teacher = Teacher::factory()->create();
            $student = Student::factory()->create();

            $schedule = Schedule::factory()->create([
                'teacher_id' => $teacher->id,
                'student_id' => $student->id,
                'day_of_week' => 'mon',
                'start_time' => '18:00',
                'end_time' => '18:25',
                'default_p2t_amount' => 100,
            ]);

            // Paused starting "today" (e.g. the student went on a break) — unrelated to the
            // lesson below, which was taught before the pause window began.
            $schedule->update([
                'paused_from' => '2026-09-20',
                'paused_until' => '2026-09-30',
            ]);

            $mondayDate = \Carbon\Carbon::parse('2026-09-14');
            $this->assertSame(1, $mondayDate->dayOfWeekIso);
            $this->assertTrue($schedule->isPausedToday());
            $this->assertFalse($schedule->isPausedOn($mondayDate->toDateString()));

            $response = $this->actingAs($teacher->user)->post(route('teacher.histories.store'), [
                'student_id' => $student->id,
                'taught_date' => $mondayDate->toDateString(),
                'time_from' => '18:00',
                'time_to' => '18:25',
                'duration' => '25',
                'video_type' => 'link',
                'video_link' => 'https://example.com/video',
            ]);

            $response->assertRedirect(route('teacher.histories.index'));
            $history = \App\Models\TeachingHistory::sole();
            $this->assertSame(100, $history->p2t_amount);
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }

    public function test_logging_a_session_is_rejected_when_the_only_schedule_had_already_expired_by_the_taught_date(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();

        // This Temporary schedule's expiry had already passed by the taught_date itself —
        // the arrangement was over before the lesson supposedly happened, so this isn't a
        // valid late log of a past lesson; it should be rejected outright (not silently
        // accepted with a null P2T rate).
        Schedule::factory()->create([
            'teacher_id' => $teacher->id,
            'student_id' => $student->id,
            'day_of_week' => 'mon',
            'start_time' => '18:00',
            'end_time' => '18:25',
            'default_p2t_amount' => 999,
            'is_temporary' => true,
            'expires_on' => '2026-09-13',
        ]);

        $mondayDate = \Carbon\Carbon::parse('2026-09-14');
        $this->assertSame(1, $mondayDate->dayOfWeekIso);

        $response = $this->actingAs($teacher->user)->post(route('teacher.histories.store'), [
            'student_id' => $student->id,
            'taught_date' => $mondayDate->toDateString(),
            'time_from' => '18:00',
            'time_to' => '18:25',
            'duration' => '25',
            'video_type' => 'link',
            'video_link' => 'https://example.com/video',
        ]);

        $response->assertSessionHasErrors('student_id');
        $this->assertDatabaseCount('teaching_histories', 0);
    }

    public function test_logging_a_session_is_rejected_via_fallback_when_the_only_schedule_had_already_expired_by_the_taught_date(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();

        Schedule::factory()->create([
            'teacher_id' => $teacher->id,
            'student_id' => $student->id,
            'day_of_week' => 'wed',
            'start_time' => '20:00',
            'end_time' => '20:25',
            'default_p2t_amount' => 999,
            'is_temporary' => true,
            'expires_on' => '2026-09-13',
        ]);

        // Make-up lesson logged at a slot that matches neither the expired schedule's day/time,
        // and the schedule had already expired before the taught_date — no usable schedule at all.
        $mondayDate = \Carbon\Carbon::parse('2026-09-14');
        $this->assertSame(1, $mondayDate->dayOfWeekIso);

        $response = $this->actingAs($teacher->user)->post(route('teacher.histories.store'), [
            'student_id' => $student->id,
            'taught_date' => $mondayDate->toDateString(),
            'time_from' => '15:00',
            'time_to' => '15:25',
            'duration' => '25',
            'video_type' => 'link',
            'video_link' => 'https://example.com/video',
        ]);

        $response->assertSessionHasErrors('student_id');
        $this->assertDatabaseCount('teaching_histories', 0);
    }

    public function test_logging_a_session_is_rejected_when_the_only_schedule_has_not_started_yet(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();

        // Prepared in advance — starts next month, not yet in effect for a lesson taught now.
        Schedule::factory()->create([
            'teacher_id' => $teacher->id,
            'student_id' => $student->id,
            'day_of_week' => 'mon',
            'start_time' => '18:00',
            'end_time' => '18:25',
            'default_p2t_amount' => 999,
            'is_temporary' => true,
            'starts_on' => '2026-09-21',
            'expires_on' => '2026-10-31',
        ]);

        $mondayDate = \Carbon\Carbon::parse('2026-09-14');
        $this->assertSame(1, $mondayDate->dayOfWeekIso);

        $response = $this->actingAs($teacher->user)->post(route('teacher.histories.store'), [
            'student_id' => $student->id,
            'taught_date' => $mondayDate->toDateString(),
            'time_from' => '18:00',
            'time_to' => '18:25',
            'duration' => '25',
            'video_type' => 'link',
            'video_link' => 'https://example.com/video',
        ]);

        $response->assertSessionHasErrors('student_id');
        $this->assertDatabaseCount('teaching_histories', 0);
    }

    public function test_logging_a_session_is_rejected_via_fallback_when_the_only_schedule_has_not_started_yet(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();

        Schedule::factory()->create([
            'teacher_id' => $teacher->id,
            'student_id' => $student->id,
            'day_of_week' => 'wed',
            'start_time' => '20:00',
            'end_time' => '20:25',
            'default_p2t_amount' => 999,
            'is_temporary' => true,
            'starts_on' => '2026-09-21',
            'expires_on' => '2026-10-31',
        ]);

        $mondayDate = \Carbon\Carbon::parse('2026-09-14');
        $this->assertSame(1, $mondayDate->dayOfWeekIso);

        $response = $this->actingAs($teacher->user)->post(route('teacher.histories.store'), [
            'student_id' => $student->id,
            'taught_date' => $mondayDate->toDateString(),
            'time_from' => '15:00',
            'time_to' => '15:25',
            'duration' => '25',
            'video_type' => 'link',
            'video_link' => 'https://example.com/video',
        ]);

        $response->assertSessionHasErrors('student_id');
        $this->assertDatabaseCount('teaching_histories', 0);
    }

    public function test_logging_a_session_keeps_null_p2t_when_the_matching_slot_has_no_rate_set(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();

        Schedule::factory()->create([
            'teacher_id' => $teacher->id,
            'student_id' => $student->id,
            'day_of_week' => 'tue',
            'start_time' => '19:00',
            'end_time' => '19:25',
            'default_p2t_amount' => 150,
        ]);
        Schedule::factory()->create([
            'teacher_id' => $teacher->id,
            'student_id' => $student->id,
            'day_of_week' => 'mon',
            'start_time' => '18:00',
            'end_time' => '18:25',
            'default_p2t_amount' => null,
        ]);

        $mondayDate = \Carbon\Carbon::parse('2026-09-14');
        $this->assertSame(1, $mondayDate->dayOfWeekIso);

        $response = $this->actingAs($teacher->user)->post(route('teacher.histories.store'), [
            'student_id' => $student->id,
            'taught_date' => $mondayDate->toDateString(),
            'time_from' => '18:00',
            'time_to' => '18:25',
            'duration' => '25',
            'video_type' => 'link',
            'video_link' => 'https://example.com/video',
        ]);

        $response->assertRedirect(route('teacher.histories.index'));
        $history = \App\Models\TeachingHistory::sole();
        $this->assertNull($history->p2t_amount);
    }
}
