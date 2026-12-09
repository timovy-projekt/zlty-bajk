@php
    $fieldValue = fn (string $field, mixed $default = null): mixed => $restoreForm ? old($field, $default) : $default;
    $selectedBikeType = $fieldValue('bike_type', $bike->bike_type ?? null);
@endphp

<div class="mt-5 space-y-4">
    <div>
        <x-input-label :for="$formId.'-inventory-number'" :value="__('Evidenčné číslo')" />
        <x-text-input :id="$formId.'-inventory-number'" name="inventory_number" type="text" class="mt-1 block w-full" :value="$fieldValue('inventory_number', $bike?->inventory_number)" maxlength="50" required :aria-invalid="$restoreForm && $errors->has('inventory_number') ? 'true' : 'false'" :aria-describedby="$restoreForm && $errors->has('inventory_number') ? $formId.'-inventory-number-error' : null" />
        @if ($restoreForm)
            <x-input-error :id="$formId.'-inventory-number-error'" :messages="$errors->get('inventory_number')" class="mt-2" />
        @endif
    </div>

    @if (! $bike)
        <div>
            <x-input-label :for="$formId.'-serial-number'" :value="__('Sériové číslo')" />
            <x-text-input :id="$formId.'-serial-number'" name="serial_number" type="text" class="mt-1 block w-full" :value="$fieldValue('serial_number')" maxlength="100" :aria-invalid="$restoreForm && $errors->has('serial_number') ? 'true' : 'false'" :aria-describedby="$restoreForm && $errors->has('serial_number') ? $formId.'-serial-number-error' : null" />
            @if ($restoreForm)
                <x-input-error :id="$formId.'-serial-number-error'" :messages="$errors->get('serial_number')" class="mt-2" />
            @endif
        </div>
    @endif

    <div>
        <x-input-label :for="$formId.'-model'" :value="__('Model')" />
        <x-text-input :id="$formId.'-model'" name="model" type="text" class="mt-1 block w-full" :value="$fieldValue('model', $bike?->model)" maxlength="150" :aria-invalid="$restoreForm && $errors->has('model') ? 'true' : 'false'" :aria-describedby="$restoreForm && $errors->has('model') ? $formId.'-model-error' : null" />
        @if ($restoreForm)
            <x-input-error :id="$formId.'-model-error'" :messages="$errors->get('model')" class="mt-2" />
        @endif
    </div>

    <div>
        <x-input-label :for="$formId.'-bike-type'" :value="__('Typ bicykla')" />
        <select id="{{ $formId }}-bike-type" name="bike_type" required
            aria-invalid="{{ $restoreForm && $errors->has('bike_type') ? 'true' : 'false' }}"
            @if ($restoreForm && $errors->has('bike_type')) aria-describedby="{{ $formId }}-bike-type-error" @endif
            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-brand-500 focus:ring-brand-500 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:focus:border-brand-600 dark:focus:ring-brand-600">
            <option value="" @selected(! is_string($selectedBikeType) || ! array_key_exists($selectedBikeType, $bikeTypes))>{{ __('Vyberte typ bicykla') }}</option>
            @foreach ($bikeTypes as $value => $label)
                <option value="{{ $value }}" @selected($selectedBikeType === $value)>{{ $label }}</option>
            @endforeach
        </select>
        @if ($restoreForm)
            <x-input-error :id="$formId.'-bike-type-error'" :messages="$errors->get('bike_type')" class="mt-2" />
        @endif
    </div>

    <div>
        <x-input-label :for="$formId.'-status'" :value="__('Status')" />
        <select id="{{ $formId }}-status" name="status" required
            aria-invalid="{{ $restoreForm && $errors->has('status') ? 'true' : 'false' }}"
            @if ($restoreForm && $errors->has('status')) aria-describedby="{{ $formId }}-status-error" @endif
            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-brand-500 focus:ring-brand-500 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:focus:border-brand-600 dark:focus:ring-brand-600">
            @foreach ($statuses as $value => $label)
                <option value="{{ $value }}" @selected($fieldValue('status', $bike?->status ?? 'ready') === $value)>{{ $label }}</option>
            @endforeach
        </select>
        @if ($restoreForm)
            <x-input-error :id="$formId.'-status-error'" :messages="$errors->get('status')" class="mt-2" />
        @endif
    </div>

    <div>
        <x-input-label :for="$formId.'-notes'" :value="__('Poznámka')" />
        <textarea id="{{ $formId }}-notes" name="notes" rows="4"
            aria-invalid="{{ $restoreForm && $errors->has('notes') ? 'true' : 'false' }}"
            @if ($restoreForm && $errors->has('notes')) aria-describedby="{{ $formId }}-notes-error" @endif
            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-brand-500 focus:ring-brand-500 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:focus:border-brand-600 dark:focus:ring-brand-600">{{ $fieldValue('notes', $bike?->notes) }}</textarea>
        @if ($restoreForm)
            <x-input-error :id="$formId.'-notes-error'" :messages="$errors->get('notes')" class="mt-2" />
        @endif
    </div>
</div>
