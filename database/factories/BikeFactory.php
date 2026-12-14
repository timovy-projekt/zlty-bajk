<?php

namespace Database\Factories;

use App\Models\Bike;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Bike>
 */
class BikeFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'inventory_number' => fake()->unique()->bothify('BIKE-######'),
            'serial_number' => null,
            'model' => 'City Bike',
            'status' => 'ready',
            'notes' => null,
        ];
    }
}
