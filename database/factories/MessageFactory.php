<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\SentStatus;
use App\Enums\SmsType;
use App\Models\Batch;
use App\Models\Message;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Message>
 */
final class MessageFactory extends Factory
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
            'batch_id' => Batch::factory(),
            'recipient' => '09'.fake()->randomNumber(9),
            'type' => fake()->randomElement(SmsType::cases()),
            'status' => fake()->randomElement(SentStatus::cases()),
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

    public function queued(): self
    {
        return $this->state([
            'status' => SentStatus::Queued,
            'chunk_id' => null,
            'sent_at' => null,
        ]);
    }

    public function processing(): self
    {
        return $this->state([
            'status' => SentStatus::Processing,
        ]);
    }
}
