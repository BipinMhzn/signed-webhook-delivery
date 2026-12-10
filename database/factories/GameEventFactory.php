<?php

namespace Database\Factories;

use App\Enums\EventStatus;
use App\Enums\EventType;
use App\Models\GameEvent;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<GameEvent>
 */
class GameEventFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $eventId = 'evt_'.Str::random(8);
        $won = $this->faker->boolean();

        return [
            'event_id' => $eventId,
            'event_type' => EventType::GameCompleted,
            'payload' => [
                'event_id' => $eventId,
                'event_type' => EventType::GameCompleted->value,
                'occurred_at' => now()->format('Y-m-d\TH:i:s\Z'),
                'game' => [
                    'id' => 'gm_'.$this->faker->randomNumber(4, true),
                    'name' => $this->faker->randomElement(['Winter Spin the Wheel', 'Summer Scratch Card', 'Golden Goal Quiz']),
                ],
                'player' => [
                    'id' => 'pl_'.$this->faker->randomNumber(6, true),
                    'opted_in' => $this->faker->boolean(),
                ],
                'result' => [
                    'score' => $this->faker->numberBetween(100, 2000),
                    'won' => $won,
                    'prize' => $won ? $this->faker->randomElement(['10% discount code', 'Free shipping voucher', '50 loyalty points']) : '',
                ],
            ],
            'target_url' => 'https://example.com/hooks/test',
            'status' => EventStatus::Pending,
        ];
    }

    /**
     * Event already delivered to the client.
     */
    public function delivered(): static
    {
        return $this->state(fn () => [
            'status' => EventStatus::Delivered,
            'delivered_at' => now(),
            'last_error' => null,
        ]);
    }

    /**
     * Event that exhausted its retries.
     */
    public function failed(): static
    {
        return $this->state(fn () => [
            'status' => EventStatus::Failed,
            'last_error' => 'HTTP 503',
        ]);
    }
}
