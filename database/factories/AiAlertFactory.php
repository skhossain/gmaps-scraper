<?php

namespace Database\Factories;

use App\Models\AiAlert;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AiAlert>
 */
class AiAlertFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'wa_id' => '88017'.fake()->numerify('########'),
            'type' => $type = fake()->randomElement(array_keys(AiAlert::TYPES)),
            'kind' => AiAlert::TYPES[$type]['kind'],
            'note' => fake()->sentence(),
        ];
    }

    public function read(): static
    {
        return $this->state(fn () => ['read_at' => now()]);
    }
}
