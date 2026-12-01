<?php

namespace Database\Factories;

use App\Models\Payment;
use App\Models\PaymentRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Payment>
 */
class PaymentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'payment_request_id' => PaymentRequest::factory(),
            'amount' => '15.00',
            'paid_at' => now(),
            'method' => 'bank_transfer',
            'bank_reference' => null,
            'recorded_by' => null,
            'notes' => null,
        ];
    }
}
