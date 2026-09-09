<?php

namespace Tests\Feature\Student;

use App\Models\ClassLink;
use App\Models\Schedule;
use App\Models\Student;
use App\Models\Teacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClassLinkExpiresOnTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_shows_the_expires_on_date_read_only(): void
    {
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create(['teacher_id' => $teacher->id, 'student_id' => $student->id]);
        ClassLink::create([
            'teacher_id' => $teacher->id,
            'student_id' => $student->id,
            'class_id' => 'CL1',
            'expires_on' => '2026-12-31',
        ]);

        $response = $this->actingAs($student->user)->get(route('student.dashboard'));

        $response->assertOk();
        $response->assertSee('31/12/2026');
    }
}
