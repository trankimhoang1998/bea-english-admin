<?php

namespace Tests\Feature\Teacher;

use App\Models\Teacher;
use App\Models\TeachingHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeachingHistoryVideoFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_video_filter_none_shows_only_records_without_video(): void
    {
        $teacher = Teacher::factory()->create();
        $none = TeachingHistory::factory()->create(['teacher_id' => $teacher->id, 'video_path' => null, 'video_link' => null]);
        TeachingHistory::factory()->create(['teacher_id' => $teacher->id, 'video_path' => null, 'video_link' => 'https://youtube.com/watch?v=abc']);
        TeachingHistory::factory()->create(['teacher_id' => $teacher->id, 'video_path' => 'videos/foo.mp4', 'video_link' => null]);

        $response = $this->actingAs($teacher->user)->get(route('teacher.histories.index', ['video' => 'none']));

        $response->assertOk();
        $response->assertViewHas('histories', fn($histories) => $histories->pluck('id')->all() === [$none->id]);
    }

    public function test_video_filter_youtube_shows_only_records_with_video_link(): void
    {
        $teacher = Teacher::factory()->create();
        TeachingHistory::factory()->create(['teacher_id' => $teacher->id, 'video_path' => null, 'video_link' => null]);
        $youtube = TeachingHistory::factory()->create(['teacher_id' => $teacher->id, 'video_path' => null, 'video_link' => 'https://youtube.com/watch?v=abc']);
        TeachingHistory::factory()->create(['teacher_id' => $teacher->id, 'video_path' => 'videos/foo.mp4', 'video_link' => null]);

        $response = $this->actingAs($teacher->user)->get(route('teacher.histories.index', ['video' => 'youtube']));

        $response->assertOk();
        $response->assertViewHas('histories', fn($histories) => $histories->pluck('id')->all() === [$youtube->id]);
    }

    public function test_video_filter_server_shows_only_records_with_video_path(): void
    {
        $teacher = Teacher::factory()->create();
        TeachingHistory::factory()->create(['teacher_id' => $teacher->id, 'video_path' => null, 'video_link' => null]);
        TeachingHistory::factory()->create(['teacher_id' => $teacher->id, 'video_path' => null, 'video_link' => 'https://youtube.com/watch?v=abc']);
        $server = TeachingHistory::factory()->create(['teacher_id' => $teacher->id, 'video_path' => 'videos/foo.mp4', 'video_link' => null]);

        $response = $this->actingAs($teacher->user)->get(route('teacher.histories.index', ['video' => 'server']));

        $response->assertOk();
        $response->assertViewHas('histories', fn($histories) => $histories->pluck('id')->all() === [$server->id]);
    }
}
