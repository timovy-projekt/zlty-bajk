<?php

namespace App\Http\Requests;

use App\Http\Requests\Auth\RegisterRequest;
use App\Models\RentalApplication;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreRentalApplicationRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->can('create', RentalApplication::class) === true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'start_date' => [
                'required',
                Rule::date()->format('Y-m-d')->afterOrEqual(today()->toDateString())->beforeOrEqual('9998-12-31'),
            ],
            'bike_type' => ['required', Rule::in(['standard', 'junior', 'senior'])],
            'id_card' => ['required', 'string', 'size:8', 'regex:/\A[A-Za-z]{2}[0-9]{6}\z/'],
            'guardian_id_card' => [
                Rule::excludeIf(fn (): bool => ! $this->requiresGuardian()),
                'required', 'string', 'size:8', 'regex:/\A[A-Za-z]{2}[0-9]{6}\z/',
            ],
        ];
    }

    /** @return list<Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $startDate = $this->startDate();

            if ($validator->errors()->has('start_date') || $startDate === null) {
                return;
            }

            $birthDate = $this->user()?->date_of_birth;

            if ($birthDate === null) {
                $validator->errors()->add('rental_application', 'Na odoslanie žiadosti musí byť v profile uvedený dátum narodenia. Požiadajte správcu o jeho doplnenie.');
            } elseif ($birthDate->gt($startDate->subYearsNoOverflow(RegisterRequest::MINIMUM_AGE))) {
                $validator->errors()->add('rental_application', 'Ku dňu začiatku prenájmu musíte mať aspoň 15 rokov.');
            } elseif ($this->requiresGuardian() && ! $this->user()->guardian()->exists()) {
                $validator->errors()->add('rental_application', 'V profile chýbajú údaje zákonného zástupcu. Pred odoslaním žiadosti požiadajte správcu o ich doplnenie.');
            }
        }];
    }

    public function requiresGuardian(): bool
    {
        $birthDate = $this->user()?->date_of_birth;
        $startDate = $this->startDate();

        return $birthDate !== null && $startDate !== null
            && $birthDate->gt($startDate->subYearsNoOverflow(RegisterRequest::ADULT_AGE));
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'start_date.required' => 'Vyberte dátum začiatku prenájmu.',
            'start_date.date_format' => 'Zadajte platný dátum začiatku prenájmu.',
            'start_date.after_or_equal' => 'Začiatok prenájmu nemôže byť v minulosti.',
            'bike_type.required' => 'Vyberte typ bicykla.',
            'bike_type.in' => 'Vyberte jeden z ponúkaných typov bicykla.',
            'id_card.required' => 'Zadajte číslo občianskeho preukazu.',
            'id_card.size' => 'Číslo OP musí obsahovať dve písmená a šesť číslic.',
            'id_card.regex' => 'Číslo OP musí obsahovať dve písmená a šesť číslic.',
            'guardian_id_card.required' => 'Zadajte číslo OP zákonného zástupcu.',
            'guardian_id_card.size' => 'Číslo OP zástupcu musí obsahovať dve písmená a šesť číslic.',
            'guardian_id_card.regex' => 'Číslo OP zástupcu musí obsahovať dve písmená a šesť číslic.',
        ];
    }

    private function startDate(): ?CarbonImmutable
    {
        $value = $this->input('start_date');

        if (! is_string($value) || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value) !== 1) {
            return null;
        }

        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value);
        } catch (\InvalidArgumentException) {
            return null;
        }

        return $date->format('Y-m-d') === $value ? $date : null;
    }
}
