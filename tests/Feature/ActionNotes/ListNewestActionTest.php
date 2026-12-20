<?php

namespace Tests\Feature\ActionNotes;

use App\Enums\ActionStatus;
use App\Models\ActionNote;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\TeachingHistory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ListNewestActionTest extends TestCase
{
    use RefreshDatabase;

    public static function roles(): array
    {
        return [
            'manager' => ['manager', 'manager'],
            'vice-manager' => ['vice-manager', 'vice-manager'],
        ];
    }

    private function actingAsRole(string $role): void
    {
        $this->actingAs(User::factory()->state(['role' => $role])->create());
    }

    private function note($owner, string $date, ActionStatus $status): ActionNote
    {
        return ActionNote::factory()->create([
            'notable_type' => $owner->getMorphClass(),
            'notable_id' => $owner->getKey(),
            'action_date' => $date,
            'status' => $status,
        ]);
    }

    private function studentNamed(string $name, array $attrs = []): Student
    {
        $user = User::factory()->state(['role' => 'student', 'name' => $name, 'username' => 'legacy_' . strtolower($name)])->create();

        return Student::factory()->create(array_merge(['user_id' => $user->id], $attrs));
    }

    private function teacherNamed(string $name): Teacher
    {
        $user = User::factory()->state(['role' => 'teacher', 'name' => $name, 'username' => 'legacy_' . strtolower($name)])->create();

        return Teacher::factory()->create(['user_id' => $user->id]);
    }

    #[DataProvider('roles')]
    public function test_student_list_course_column_format(string $role, string $prefix): void
    {
        $this->actingAsRole($role);
        $a = $this->studentNamed('Alpha', ['paid_lessons' => 20, 'course' => '120 lessons (50 mins)']);
        TeachingHistory::factory()->count(2)->create(['student_id' => $a->id]);
        $this->studentNamed('Bravo', ['paid_lessons' => null, 'course' => '60 lessons']);

        $res = $this->get(route("$prefix.students.index"));

        $res->assertSee('20/2/120 lessons (50 mins)', false);
        $res->assertSee('0/0/60 lessons', false);
    }

    #[DataProvider('roles')]
    public function test_student_list_shows_newest_action_not_username(string $role, string $prefix): void
    {
        $this->actingAsRole($role);
        $s = $this->studentNamed('Alpha', ['student_id' => 'STU9001']);
        $this->note($s, '2026-12-01', ActionStatus::Done);
        $this->note($s, '2026-12-10', ActionStatus::Pending);

        $res = $this->get(route("$prefix.students.index"));

        $res->assertDontSee('legacy_alpha');
        $res->assertSee('10/12/2026');
        $res->assertSee('Not handled');
        $res->assertDontSee('01/12/2026');
        $res->assertDontSee('Done</span>', false);
    }

    #[DataProvider('roles')]
    public function test_list_shows_dash_without_notes(string $role, string $prefix): void
    {
        $this->actingAsRole($role);
        $this->studentNamed('Alpha');
        $this->teacherNamed('Tessa');

        $this->get(route("$prefix.students.index"))->assertSee('—', false);
        $this->get(route("$prefix.teachers.index"))->assertSee('—', false);
    }

    #[DataProvider('roles')]
    public function test_student_list_filters_by_newest_status(string $role, string $prefix): void
    {
        $this->actingAsRole($role);
        $a = $this->studentNamed('Alphaname');
        $b = $this->studentNamed('Bravoname');
        $c = $this->studentNamed('Charlieowner');
        $this->note($a, '2026-12-01', ActionStatus::Done);
        $this->note($a, '2026-12-10', ActionStatus::Pending);
        $this->note($b, '2026-12-05', ActionStatus::Done);

        $this->get(route("$prefix.students.index", ['status' => 'done']))
            ->assertSee('Bravoname')->assertDontSee('Alphaname')->assertDontSee('Charlieowner');

        $this->get(route("$prefix.students.index", ['status' => 'none']))
            ->assertSee('Charlieowner')->assertDontSee('Alphaname')->assertDontSee('Bravoname');
    }

    #[DataProvider('roles')]
    public function test_teacher_list_newest_action_and_filter(string $role, string $prefix): void
    {
        $this->actingAsRole($role);
        $a = $this->teacherNamed('Alphateach');
        $b = $this->teacherNamed('Bravoteach');
        $c = $this->teacherNamed('Charlieteach');
        $this->note($a, '2026-12-01', ActionStatus::Done);
        $this->note($a, '2026-12-10', ActionStatus::Pending);
        $this->note($b, '2026-12-05', ActionStatus::Done);

        $res = $this->get(route("$prefix.teachers.index"));
        $res->assertDontSee('legacy_alphateach');
        $res->assertSee('10/12/2026');
        $res->assertSee('Not handled');
        $res->assertSee('Show P2T');

        $this->get(route("$prefix.teachers.index", ['status' => 'done']))
            ->assertSee('Bravoteach')->assertDontSee('Alphateach')->assertDontSee('Charlieteach');
        $this->get(route("$prefix.teachers.index", ['status' => 'none']))
            ->assertSee('Charlieteach')->assertDontSee('Alphateach')->assertDontSee('Bravoteach');
    }

    public function test_filter_and_search_combine_and_persist_in_pagination(): void
    {
        $this->actingAsRole('manager');
        Student::factory()->count(11)->create()->each(fn ($s) => $this->note($s, '2026-12-01', ActionStatus::Pending));

        $res = $this->get(route('manager.students.index', ['status' => 'pending', 'search' => '']));

        $res->assertSee('status=pending', false);
    }

    public function test_list_query_count_is_constant(): void
    {
        $this->actingAsRole('manager');
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(route('manager.students.index'))->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        Student::factory()->count(3)->create()->each(fn ($s) => $this->note($s, '2026-12-01', ActionStatus::Done));
        $three = $count();
        Student::factory()->count(7)->create()->each(fn ($s) => $this->note($s, '2026-12-01', ActionStatus::Done));
        $ten = $count();

        $this->assertSame($three, $ten);
    }
}
