<?php

namespace App\Http\Requests;

use App\Http\Controllers\Admin\BikeController;
use App\Models\Bike;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreBikeRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->can('access-admin-dashboard') === true
            && $this->user()->hasVerifiedEmail();
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'inventory_number' => ['required', 'string', 'max:50', Rule::unique(Bike::class)],
            'serial_number' => ['nullable', 'string', 'max:100', Rule::unique(Bike::class)],
            'model' => ['nullable', 'string', 'max:150'],
            'bike_type' => ['required', 'string', 'max:30', Rule::exists('bike_types', 'code')],
            'status' => ['required', Rule::in(array_keys(BikeController::STATUSES))],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'inventory_number' => 'evidenčné číslo',
            'serial_number' => 'sériové číslo',
            'model' => 'model',
            'bike_type' => 'typ bicykla',
            'status' => 'stav bicykla',
            'notes' => 'poznámka',
        ];
    }
}
