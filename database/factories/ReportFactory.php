<?php

namespace Database\Factories;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class ReportFactory extends Factory
{
    public function definition(): array
    {
        return ['customer_id' => Customer::factory(), 'updated_by' => User::factory(), 'date' => today(), 'kind' => 'monthly', 'fields' => [], 'snapshot' => ['settings' => []]];
    }
}
