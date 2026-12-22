<?php

namespace Database\Factories;

use App\Models\AttitudeCriterion;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<AttitudeCriterion>
 */
class AttitudeCriterionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->words(2, true);

        return [
            'id' => 'ATTITUDE-'.Str::uuid(),
            'code' => Str::upper(Str::slug($name, '_')),
            'name' => Str::title($name),
            'definition' => fake()->sentence(),
            'sort_order' => fake()->numberBetween(1, 20),
            'is_active' => true,
        ];
    }
}
