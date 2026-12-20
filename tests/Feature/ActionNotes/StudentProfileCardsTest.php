<?php

namespace Tests\Feature\ActionNotes;

use App\Models\Student;
use App\Models\TeachingHistory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentProfileCardsTest extends TestCase
{
    use RefreshDatabase;

    private function student(?int $paid): Student
    {
        $student = Student::factory()->create(['paid_lessons' => $paid]);
        TeachingHistory::factory()->count(3)->create(['student_id' => $student->id]);
        return $student;
    }

    public function test_manager_profile_shows_studied_and_paid(): void
    {
        $student = $this->student(20);
        $this->actingAs(User::factory()->manager()->create())
            ->get(route('manager.students.show', $student))
            ->assertOk()->assertSee('Studied')->assertSee('Paid')->assertSee('20')
            ->assertDontSee('Total Lessons')->assertDontSee('3 lessons');
    }

    public function test_vice_manager_profile_shows_studied_and_paid(): void
    {
        $student = $this->student(20);
        $this->actingAs(User::factory()->create(['role' => 'vice-manager']))
            ->get(route('vice-manager.students.show', $student))
            ->assertOk()->assertSee('Studied')->assertSee('Paid')->assertSee('20')
            ->assertDontSee('Total Lessons')->assertDontSee('3 lessons');
    }

    public function test_paid_null_shows_zero(): void
    {
        $student = $this->student(null);
        $this->actingAs(User::factory()->manager()->create())
            ->get(route('manager.students.show', $student))
            ->assertOk()->assertSeeInOrder(['Paid</dt>', '0</dd>'], false);
    }
}
