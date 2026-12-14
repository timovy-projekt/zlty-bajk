<?php

namespace App\Http\Resources;

use App\Models\Rental;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\MissingValue;

/** @mixin Rental */
class RentalResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array{
     *     id: int,
     *     status: string,
     *     starts_at: ?string,
     *     ends_at: ?string,
     *     bike: array{id: int, inventory_number: string, model: ?string}|null|MissingValue,
     *     payment_requests: AnonymousResourceCollection,
     *     contract_url: ?string
     * }
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'starts_at' => $this->starts_at?->toIso8601String(),
            'ends_at' => $this->ends_at?->toIso8601String(),
            'bike' => $this->whenLoaded('bike', fn (): array => [
                'id' => $this->bike->id,
                'inventory_number' => $this->bike->inventory_number,
                'model' => $this->bike->model,
            ]),
            'payment_requests' => PaymentRequestResource::collection($this->whenLoaded('paymentRequests')),
            'contract_url' => $request->user()?->can('view', $this->resource) === true
                ? route('documents.rental.show', $this->resource)
                : null,
        ];
    }
}
