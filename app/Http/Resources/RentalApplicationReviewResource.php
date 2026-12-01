<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\MissingValue;

/** @mixin User */
class RentalApplicationReviewResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array{
     *     date_of_birth: ?string,
     *     id_number: ?string,
     *     phone: ?string,
     *     is_active: bool,
     *     email_verified: bool,
     *     guardian: array{first_name: string, last_name: string, date_of_birth: ?string, id_number: ?string, email: string, phone: ?string}|null|MissingValue
     * }
     */
    public function toArray(Request $request): array
    {
        return [
            'date_of_birth' => $this->date_of_birth?->toDateString(),
            'id_number' => $this->id_number,
            'phone' => $this->phone,
            'is_active' => $this->is_active,
            'email_verified' => $this->hasVerifiedEmail(),
            'guardian' => $this->whenLoaded('guardian', fn (): array => [
                'first_name' => $this->guardian->first_name,
                'last_name' => $this->guardian->last_name,
                'date_of_birth' => $this->guardian->date_of_birth?->toDateString(),
                'id_number' => $this->guardian->id_number,
                'email' => $this->guardian->email,
                'phone' => $this->guardian->phone,
            ]),
        ];
    }
}
