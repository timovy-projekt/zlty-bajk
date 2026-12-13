<?php

namespace App\Http\Requests;

use App\Http\Controllers\Admin\BikeController;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexBikeRequest extends FormRequest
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
            'q' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'string', Rule::in(array_keys(BikeController::STATUSES))],
            'per_page' => ['sometimes', 'integer', Rule::in(BikeController::PER_PAGE_OPTIONS)],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}
