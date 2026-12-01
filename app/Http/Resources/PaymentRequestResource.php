<?php

namespace App\Http\Resources;

use App\Models\PaymentRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PaymentRequest */
class PaymentRequestResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array{
     *     id: int,
     *     type: string,
     *     amount: string,
     *     currency: string,
     *     due_date: ?string,
     *     payment_reference: string,
     *     status: string,
     *     paid_amount: string,
     *     paid: bool
     * }
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'due_date' => $this->due_date?->toDateString(),
            'payment_reference' => $this->payment_reference,
            'status' => $this->status,
            'paid_amount' => $this->paid_amount ?? '0.00',
            'paid' => $this->isPaid(),
        ];
    }
}
