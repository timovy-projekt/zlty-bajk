<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\RentalFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Rental extends Model
{
    /** @use HasFactory<RentalFactory> */
    use HasFactory;

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<RentalApplication, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(RentalApplication::class, 'application_id');
    }

    /** @return BelongsTo<Bike, $this> */
    public function bike(): BelongsTo
    {
        return $this->belongsTo(Bike::class);
    }

    /** @return HasMany<PaymentRequest, $this> */
    public function paymentRequests(): HasMany
    {
        return $this->hasMany(PaymentRequest::class);
    }

    /** @param Builder<Rental> $query */
    #[Scope]
    protected function blockingPeriod(Builder $query, CarbonInterface $startDate, CarbonInterface $endDate): void
    {
        $query->where(function (Builder $occupied) use ($startDate, $endDate): void {
            $occupied->where('status', 'overdue')
                ->orWhere(fn (Builder $late): Builder => $late
                    ->where('status', 'active')
                    ->where('ends_at', '<=', now()))
                ->orWhere(fn (Builder $overlapping): Builder => $overlapping
                    ->whereIn('status', ['reserved', 'active'])
                    ->where('starts_at', '<', $endDate)
                    ->where('ends_at', '>', $startDate));
        });
    }

    /** @param Builder<Rental> $query */
    #[Scope]
    protected function withDisplayDetails(Builder $query): void
    {
        $query->with([
            'bike:id,inventory_number,model',
            'paymentRequests' => fn (HasMany $query): HasMany => $query
                ->withSum('payments as paid_amount', 'amount')
                ->orderBy('due_date')
                ->orderBy('id'),
        ]);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'application_id' => 'integer',
            'user_id' => 'integer',
            'bike_id' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'handed_over_at' => 'datetime',
            'returned_at' => 'datetime',
        ];
    }
}
