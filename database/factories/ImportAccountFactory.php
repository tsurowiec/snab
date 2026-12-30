<?php

namespace Database\Factories;

use App\Models\ImportAccount;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ImportAccount>
 */
class ImportAccountFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory()->withYnabToken(),
            'ynab_id' => fake()->uuid(),
            'name' => fake()->words(2, true),
            'type' => 'revolut',
        ];
    }

    public function alior(): static
    {
        return $this->state(['type' => 'alior']);
    }
}
