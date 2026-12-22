<?php

namespace Database\Factories;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use Illuminate\Database\Eloquent\Factories\Factory;

class BalanceCheckFactory extends Factory
{
    protected $model = BalanceCheck::class;

    public function definition()
    {
        return [
            'account_id' => Account::factory(),
            'at' => now()->endOfDay(),
            'balance' => $this->faker->numberBetween(100, 10000),
            'source' => BalanceCheck::TYPED,
        ];
    }
}
