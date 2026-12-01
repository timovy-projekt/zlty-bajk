<?php

namespace Database\Factories;

use App\Models\PaymentRequest;
use App\Models\Rental;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PaymentRequest>
 */
class PaymentRequestFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'rental_id' => Rental::factory(),
            'type' => 'rental_fee',
            'amount' => '15.00',
            'currency' => 'EUR',
            'due_date' => now()->addWeek()->toDateString(),
            'payment_reference' => fake()->unique()->numerify('##########'),
            'status' => 'issued',
            'description' => null,
        ];
    }
}
