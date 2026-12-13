<?php

namespace App\Http\Requests;

use App\Models\Bike;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

class UpdateBikeRequest extends StoreBikeRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $rules = parent::rules();
        $rules['inventory_number'] = ['required', 'string', 'max:50', Rule::unique(Bike::class)->ignore($this->route('bike'))];
        unset($rules['serial_number']);

        return $rules;
    }
}
