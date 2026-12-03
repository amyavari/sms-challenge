<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\SmsType;
use App\Models\Batch;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Batch>
 */
final class BatchFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'reference' => fake()->uuid(),
            'type' => fake()->randomElement(SmsType::cases()),
            'text' => fake()->sentence(),
            'recipients_count' => fake()->numberBetween(10, 50),
            'total_cost' => fake()->numberBetween(100, 400),
        ];
    }

    public function normal(): self
    {
        return $this->state([
            'type' => SmsType::Normal,
        ]);
    }

    public function express(): self
    {
        return $this->state([
            'type' => SmsType::Express,
        ]);
    }
}
