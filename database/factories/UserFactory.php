<?php

namespace Database\Factories;

use App\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

class UserFactory extends Factory
{
    public function definition(): array
    {
        return ['company_id' => Company::factory(), 'name' => fake()->name(), 'email' => fake()->safeEmail(), 'login_id' => fake()->unique()->bothify('user-########'), 'password' => 'test-password'];
    }
}
