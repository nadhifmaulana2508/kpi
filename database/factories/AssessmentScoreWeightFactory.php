<?php

namespace Database\Factories;

use App\Models\AssessmentScoreWeight;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AssessmentScoreWeight>
 */
class AssessmentScoreWeightFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'id' => 'GLOBAL',
            'kpi_percent' => 70,
            'attitude_percent' => 30,
            'updated_by_employee_id' => null,
        ];
    }
}
