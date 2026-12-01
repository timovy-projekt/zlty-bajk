<?php

namespace App\Models;

use Database\Factories\PaymentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    /** @use HasFactory<PaymentFactory> */
    use HasFactory;

    /** @return BelongsTo<PaymentRequest, $this> */
    public function paymentRequest(): BelongsTo
    {
        return $this->belongsTo(PaymentRequest::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'payment_request_id' => 'integer',
            'amount' => 'decimal:2',
            'paid_at' => 'datetime',
            'recorded_by' => 'integer',
        ];
    }
}
