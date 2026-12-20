<?php

namespace Database\Factories;

use App\Domains\Goal\Models\Goal;
use Illuminate\Database\Eloquent\Factories\Factory;

class GoalFactory extends Factory
{
    protected $model = Goal::class;

    public function definition()
    {
        return [
            'name' => $this->faker->words(2, true),
            'amount' => 10000,
            'starts_on' => now()->toDateString(),
            'due_on' => now()->addMonths(3)->toDateString(),
        ];
    }
}
