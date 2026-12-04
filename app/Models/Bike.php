<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\BikeFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Bike extends Model
{
    /** @use HasFactory<BikeFactory> */
    use HasFactory;

    /** @return HasMany<Rental, $this> */
    public function rentals(): HasMany
    {
        return $this->hasMany(Rental::class);
    }

    /** @param Builder<Bike> $query */
    #[Scope]
    protected function availableForRental(Builder $query, string $bikeType, CarbonInterface $startDate, CarbonInterface $endDate): void
    {
        $query->where('status', 'ready')
            ->where('bike_type', $bikeType)
            ->whereDoesntHave('rentals', fn (Builder $rentals): Builder => $rentals
                ->blockingPeriod($startDate, $endDate));
    }
}
