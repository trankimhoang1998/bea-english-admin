<?php

namespace Tests\Feature\ViceManager;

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

    public function test_index_shows_the_expires_on_date_read_only(): void
    {
        $viceManager = User::factory()->state(['role' => 'vice-manager'])->create();
        $teacher = Teacher::factory()->create();
        $student = Student::factory()->create();
        Schedule::factory()->create(['teacher_id' => $teacher->id, 'student_id' => $student->id]);
        ClassLink::create([
            'teacher_id' => $teacher->id,
            'student_id' => $student->id,
            'class_id' => 'CL1',
            'expires_on' => '2026-12-31',
        ]);

        $response = $this->actingAs($viceManager)->get(route('vice-manager.class-links.index'));

        $response->assertOk();
        $response->assertSee('31/12/2026');
    }
}
