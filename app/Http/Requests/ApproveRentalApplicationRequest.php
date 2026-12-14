<?php

namespace App\Http\Requests;

use App\Models\RentalApplication;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ApproveRentalApplicationRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $application = $this->route('rentalApplication');

        return $application instanceof RentalApplication
            && $this->user()?->can('review', $application) === true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'notes.string' => 'Poznámka musí byť text.',
            'notes.max' => 'Poznámka môže obsahovať najviac 5000 znakov.',
        ];
    }
}
