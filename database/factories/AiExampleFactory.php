<?php

namespace Database\Factories;

use App\Models\AiExample;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AiExample>
 */
class AiExampleFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'types' => fake()->randomElement([null, 'SCH', 'HSP', 'POS']),
            'question' => fake()->sentence().'?',
            'answer' => fake()->paragraph(),
        ];
    }
}
