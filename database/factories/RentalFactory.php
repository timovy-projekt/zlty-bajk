<?php

namespace Database\Factories;

use App\Models\Bike;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Rental>
 */
class RentalFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'application_id' => RentalApplication::factory()->state([
                'status' => RentalApplication::STATUS_APPROVED,
                'reviewed_at' => now(),
                'reviewed_by' => User::factory()->admin(),
            ]),
            'user_id' => fn (array $attributes): int => RentalApplication::findOrFail($attributes['application_id'])->user_id,
            'bike_id' => Bike::factory(),
            'status' => 'reserved',
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addYear(),
            'handed_over_at' => null,
            'returned_at' => null,
            'notes' => null,
        ];
    }
}
