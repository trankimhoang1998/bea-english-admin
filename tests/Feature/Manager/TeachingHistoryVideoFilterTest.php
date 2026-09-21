<?php

namespace Tests\Feature\Manager;

use App\Models\TeachingHistory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeachingHistoryVideoFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_video_filter_none_shows_only_records_without_video(): void
    {
        $manager = User::factory()->manager()->create();
        $none = TeachingHistory::factory()->create(['video_path' => null, 'video_link' => null]);
        TeachingHistory::factory()->create(['video_path' => null, 'video_link' => 'https://youtube.com/watch?v=abc']);
        TeachingHistory::factory()->create(['video_path' => 'videos/foo.mp4', 'video_link' => null]);

        $response = $this->actingAs($manager)->get(route('manager.histories.index', ['video' => 'none']));

        $response->assertOk();
        $response->assertViewHas('histories', fn($histories) => $histories->pluck('id')->all() === [$none->id]);
    }

    public function test_video_filter_youtube_shows_only_records_with_video_link(): void
    {
        $manager = User::factory()->manager()->create();
        TeachingHistory::factory()->create(['video_path' => null, 'video_link' => null]);
        $youtube = TeachingHistory::factory()->create(['video_path' => null, 'video_link' => 'https://youtube.com/watch?v=abc']);
        TeachingHistory::factory()->create(['video_path' => 'videos/foo.mp4', 'video_link' => null]);

        $response = $this->actingAs($manager)->get(route('manager.histories.index', ['video' => 'youtube']));

        $response->assertOk();
        $response->assertViewHas('histories', fn($histories) => $histories->pluck('id')->all() === [$youtube->id]);
    }

    public function test_video_filter_server_shows_only_records_with_video_path(): void
    {
        $manager = User::factory()->manager()->create();
        TeachingHistory::factory()->create(['video_path' => null, 'video_link' => null]);
        TeachingHistory::factory()->create(['video_path' => null, 'video_link' => 'https://youtube.com/watch?v=abc']);
        $server = TeachingHistory::factory()->create(['video_path' => 'videos/foo.mp4', 'video_link' => null]);

        $response = $this->actingAs($manager)->get(route('manager.histories.index', ['video' => 'server']));

        $response->assertOk();
        $response->assertViewHas('histories', fn($histories) => $histories->pluck('id')->all() === [$server->id]);
    }

    public function test_no_video_filter_shows_all_records(): void
    {
        $manager = User::factory()->manager()->create();
        TeachingHistory::factory()->create(['video_path' => null, 'video_link' => null]);
        TeachingHistory::factory()->create(['video_path' => null, 'video_link' => 'https://youtube.com/watch?v=abc']);
        TeachingHistory::factory()->create(['video_path' => 'videos/foo.mp4', 'video_link' => null]);

        $response = $this->actingAs($manager)->get(route('manager.histories.index'));

        $response->assertOk();
        $response->assertViewHas('histories', fn($histories) => $histories->count() === 3);
    }
}
