<?php

namespace Tests\Feature\ViceManager;

use App\Models\TeachingHistory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Learning/Teaching History block passes its rows to Alpine inside a
 * double-quoted x-data attribute. Raw JSON quotes would terminate the
 * attribute and leak the JS source onto the page.
 */
class ShowHistoryAlpineDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_show_history_rows_do_not_break_x_data_attribute(): void
    {
        $viceManager = User::factory()->state(['role' => 'vice-manager'])->create();
        $history = TeachingHistory::factory()->create(['p2t_amount' => 150]);

        $response = $this->actingAs($viceManager)
            ->get(route('vice-manager.students.show', $history->student_id));

        $response->assertOk();
        $response->assertDontSee('rows: [{"', false);
        $response->assertDontSee('this.ftt) return false', false);
        $response->assertSee('rows: JSON.parse(', false);
    }

    public function test_teacher_show_history_rows_do_not_break_x_data_attribute(): void
    {
        $viceManager = User::factory()->state(['role' => 'vice-manager'])->create();
        $history = TeachingHistory::factory()->create(['p2t_amount' => 150]);

        $response = $this->actingAs($viceManager)
            ->get(route('vice-manager.teachers.show', $history->teacher_id));

        $response->assertOk();
        $response->assertDontSee('rows: [{"', false);
        $response->assertSee('rows: JSON.parse(', false);
    }
}
