<?php

namespace Database\Factories;

use App\Enums\ActionStatus;
use App\Models\Student;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\ActionNote>
 */
class ActionNoteFactory extends Factory
{
    public function definition(): array
    {
        return [
            'notable_type' => 'student',
            'notable_id' => Student::factory(),
            'action_date' => now()->toDateString(),
            'content' => fake()->sentence(),
            'status' => ActionStatus::Pending,
            'created_by' => null,
        ];
    }
}
