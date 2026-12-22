<?php

namespace Database\Factories;

use App\Models\AttitudeCriterion;
use App\Models\AttitudeRubric;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<AttitudeRubric>
 */
class AttitudeRubricFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $score = fake()->numberBetween(1, 5);

        return [
            'id' => 'ATTITUDE-RUBRIC-'.Str::uuid(),
            'attitude_criterion_id' => AttitudeCriterion::factory(),
            'score' => $score,
            'label' => 'Skor '.$score,
            'description' => fake()->sentence(),
        ];
    }
}
