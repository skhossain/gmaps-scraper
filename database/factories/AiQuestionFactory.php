<?php

namespace Database\Factories;

use App\Models\AiQuestion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AiQuestion>
 */
class AiQuestionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'topic' => fake()->unique()->sentence(4).'?',
            'types' => fake()->randomElement([null, 'SCH', 'HSP']),
            'asked' => fake()->numberBetween(1, 10),
            'last_wa_id' => '88017'.fake()->numerify('########'),
            'last_asked_at' => now(),
        ];
    }

    public function resolved(string $resolution = 'knowledge'): static
    {
        return $this->state(fn () => ['resolved_at' => now(), 'resolution' => $resolution]);
    }
}
