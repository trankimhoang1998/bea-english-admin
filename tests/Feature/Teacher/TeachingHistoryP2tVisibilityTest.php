<?php

namespace Tests\Feature\Teacher;

use App\Models\Teacher;
use App\Models\TeachingHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeachingHistoryP2tVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_history_index_hides_p2t_when_show_p2t_is_false(): void
    {
        $teacher = Teacher::factory()->create(['show_p2t' => false]);
        TeachingHistory::factory()->create(['teacher_id' => $teacher->id, 'p2t_amount' => 100]);

        $response = $this->actingAs($teacher->user)->get(route('teacher.histories.index'));

        $response->assertOk();
        $response->assertDontSee('P2T');
    }

    public function test_history_index_shows_p2t_when_show_p2t_is_true(): void
    {
        $teacher = Teacher::factory()->create(['show_p2t' => true]);
        TeachingHistory::factory()->create(['teacher_id' => $teacher->id, 'p2t_amount' => 100]);

        $response = $this->actingAs($teacher->user)->get(route('teacher.histories.index'));

        $response->assertOk();
        $response->assertSee('P2T');
    }
}
