<?php

namespace Database\Factories;

use App\Domains\Account\Models\Account;
use Illuminate\Database\Eloquent\Factories\Factory;

class AccountFactory extends Factory
{
    protected $model = Account::class;

    public function definition()
    {
        return [
            'name' => $this->faker->unique()->words(2, true),
            'kind' => Account::CURRENT,
            'currency' => config('hisabi.currency'),
            'numbers' => [],
        ];
    }
}
