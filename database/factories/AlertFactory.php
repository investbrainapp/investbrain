<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Alert;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Alert>
 */
class AlertFactory extends Factory
{
    /**
     * Define the model's default state: a price alert that has recorded the price is not yet past its line.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'type' => Alert::TYPE_PRICE,
            'symbol' => 'AAPL',
            'metric' => Alert::METRIC_PRICE,
            'direction' => Alert::DIRECTION_BELOW,
            'threshold' => 180,
            'repeat' => Alert::REPEAT_EVERY_CROSSING,
            'enabled' => true,
            'armed' => true,
            'was_past' => false,
        ];
    }

    /**
     * An alert that hasn't checked its value yet.
     */
    public function unchecked(): static
    {
        return $this->state(fn () => ['was_past' => null, 'armed' => true]);
    }

    public function once(): static
    {
        return $this->state(fn () => ['repeat' => Alert::REPEAT_ONCE]);
    }

    /**
     * An AI watch, checked each weekday, that last found its condition not met.
     */
    public function aiWatch(string $prompt = 'Any of my holdings announces a dividend cut'): static
    {
        return $this->state(fn () => [
            'type' => Alert::TYPE_AI_WATCH,
            'symbol' => null,
            'metric' => Alert::METRIC_AI,
            'direction' => Alert::DIRECTION_ABOVE,
            'threshold' => 1,
            'prompt' => $prompt,
            'check_frequency' => Alert::FREQUENCY_DAILY,
        ]);
    }

    public function portfolio(string $metric = Alert::METRIC_MARKET_GAIN_PERCENT, ?string $portfolioId = null): static
    {
        return $this->state(fn () => [
            'type' => Alert::TYPE_PORTFOLIO,
            'symbol' => null,
            'portfolio_id' => $portfolioId,
            'metric' => $metric,
            'direction' => Alert::DIRECTION_ABOVE,
            'threshold' => 25,
        ]);
    }
}
