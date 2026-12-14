<?php

namespace App\Http\Resources;

use App\Models\RentalApplication;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\MissingValue;

/** @mixin RentalApplication */
class RentalApplicationResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array{
     *     id: int,
     *     user_id: int,
     *     status: string,
     *     start_date: ?string,
     *     end_date: ?string,
     *     bike_type: ?string,
     *     submitted_at: ?string,
     *     reviewed_at: ?string,
     *     reviewed_by: ?int,
     *     created_at: ?string,
     *     updated_at: ?string,
     *     notes: string|null|MissingValue,
     *     customer: array{id: int, first_name: string, last_name: string, email: string}|null|MissingValue,
     *     rental: RentalResource,
     *     actions: array{approve: ?string, reject: ?string}|array{cancel: ?string}|MissingValue,
     *     review_details: RentalApplicationReviewResource|MissingValue
     * }
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'status' => $this->status,
            'start_date' => $this->start_date?->toDateString(),
            'end_date' => $this->end_date?->toDateString(),
            'bike_type' => $this->bike_type,
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            'reviewed_by' => $this->reviewed_by,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'notes' => $this->when($request->user()?->isAdmin() === true, $this->notes),
            'customer' => $this->whenLoaded('user', fn (): array => [
                'id' => $this->user->id,
                'first_name' => $this->user->first_name,
                'last_name' => $this->user->last_name,
                'email' => $this->user->email,
            ]),
            'rental' => new RentalResource($this->whenLoaded('rental')),
            'actions' => $this->when(
                $request->user()?->can('review', $this->resource) === true
                    || $request->user()?->can('cancel', $this->resource) === true,
                function () use ($request): array {
                    $canReview = $this->status === RentalApplication::STATUS_SUBMITTED
                        && $this->reviewed_at === null && $this->reviewed_by === null
                        && $this->whenLoaded('rental') === null;

                    if ($request->user()->cannot('review', $this->resource)) {
                        return [
                            'cancel' => $canReview && ! $this->submitted_at->isFuture()
                                ? route('api.v1.rental-applications.cancel', $this->resource)
                                : null,
                        ];
                    }

                    return [
                        'approve' => $canReview && $this->start_date !== null && $this->end_date !== null && $this->bike_type !== null
                            ? route('api.v1.admin.rental-applications.approve', $this->resource)
                            : null,
                        'reject' => $canReview ? route('api.v1.admin.rental-applications.reject', $this->resource) : null,
                    ];
                },
            ),
            'review_details' => $this->when(
                $request->user()?->can('review', $this->resource) === true
                    && $this->resource->relationLoaded('user'),
                fn (): RentalApplicationReviewResource => new RentalApplicationReviewResource($this->user),
            ),
        ];
    }
}
