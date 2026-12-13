@props(['bike', 'statuses', 'bikeTypes'])

@php
    $statusMeta = match ($bike->status) {
        'ready' => ['type' => 'success', 'label' => 'Pripravený'],
        'maintenance' => ['type' => 'warning', 'label' => 'V servise'],
        'retired' => ['type' => 'neutral', 'label' => 'Vyradený'],
        'lost' => ['type' => 'danger', 'label' => 'Stratený'],
        default => ['type' => 'neutral', 'label' => $bike->status],
    };
    $canUpdateBike = \Illuminate\Support\Facades\Route::has('admin.bikes.update');
    $canDeleteBike = \Illuminate\Support\Facades\Route::has('admin.bikes.destroy');
    $editFormId = 'edit-bike-'.$bike->id;
    $deleteModalId = 'delete-bike-'.$bike->id;
    $restoreEditForm = old('_bike_form') === $editFormId;
    $bikeType = $bike->bike_type ?? null;
@endphp

<x-card x-data>
    <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <p class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">
                {{ __('Bicykel #:id', ['id' => $bike->id]) }}
            </p>

            <h3 class="mt-1 text-lg font-semibold text-gray-900 dark:text-gray-100">
                {{ $bike->inventory_number }}
            </h3>

            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                {{ $bike->model ?: __('Model neuvedený') }}
            </p>
        </div>

        <x-badge :type="$statusMeta['type']">
            {{ $statusMeta['label'] }}
        </x-badge>
    </div>

    <dl class="mt-5 grid grid-cols-1 gap-4 border-t border-gray-100 pt-5 dark:border-gray-700 sm:grid-cols-2 lg:grid-cols-3">
        <div>
            <dt class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('ID') }}</dt>
            <dd class="mt-1 text-sm text-gray-900 dark:text-gray-100">#{{ $bike->id }}</dd>
        </div>

        <div>
            <dt class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Evidenčné číslo') }}</dt>
            <dd class="mt-1 text-sm text-gray-900 dark:text-gray-100">{{ $bike->inventory_number }}</dd>
        </div>

        <div>
            <dt class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Sériové číslo') }}</dt>
            <dd class="mt-1 text-sm text-gray-900 dark:text-gray-100">{{ $bike->serial_number ?: '—' }}</dd>
        </div>

        <div>
            <dt class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Model') }}</dt>
            <dd class="mt-1 text-sm text-gray-900 dark:text-gray-100">{{ $bike->model ?: '—' }}</dd>
        </div>

        <div>
            <dt class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Typ bicykla') }}</dt>
            <dd class="mt-1 text-sm text-gray-900 dark:text-gray-100">
                {{ $bikeType === null || $bikeType === '' ? __('Neuvedený') : ($bikeTypes[$bikeType] ?? __('Neznámy typ: :type', ['type' => $bikeType])) }}
            </dd>
        </div>

        <div>
            <dt class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Vytvorené') }}</dt>
            <dd class="mt-1 text-sm text-gray-900 dark:text-gray-100">
                {{ \Illuminate\Support\Carbon::parse($bike->created_at)->format('d.m.Y H:i') }}
            </dd>
        </div>

        <div>
            <dt class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Aktualizované') }}</dt>
            <dd class="mt-1 text-sm text-gray-900 dark:text-gray-100">
                {{ \Illuminate\Support\Carbon::parse($bike->updated_at)->format('d.m.Y H:i') }}
            </dd>
        </div>
    </dl>

    @if (filled($bike->notes))
        <div class="mt-5 border-t border-gray-100 pt-4 dark:border-gray-700">
            <p class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Poznámka') }}</p>
            <p class="mt-1 whitespace-pre-line text-sm text-gray-900 dark:text-gray-100">{{ $bike->notes }}</p>
        </div>
    @endif

    <div class="mt-5 flex flex-wrap gap-3 border-t border-gray-100 pt-4 dark:border-gray-700">
        <x-secondary-button x-on:click="$dispatch('open-modal', '{{ $editFormId }}')" :aria-label="__('Upraviť bicykel :number', ['number' => $bike->inventory_number])">
            {{ __('Upraviť') }}
        </x-secondary-button>
        <x-danger-button type="button" x-on:click="$dispatch('open-modal', '{{ $deleteModalId }}')" :aria-label="__('Odstrániť bicykel :number', ['number' => $bike->inventory_number])">
            {{ __('Odstrániť') }}
        </x-danger-button>
    </div>
</x-card>

<x-modal :name="$editFormId" :show="$restoreEditForm && $errors->any()" focusable>
    <form method="POST" @if ($canUpdateBike) action="{{ route('admin.bikes.update', $bike->id) }}" @else x-on:submit.prevent @endif class="p-6" role="dialog" aria-modal="true" aria-labelledby="{{ $editFormId }}-title">
        @csrf
        @method('PATCH')
        <input type="hidden" name="_bike_form" value="{{ $editFormId }}">
        <h2 id="{{ $editFormId }}-title" class="text-lg font-semibold text-gray-900 dark:text-gray-100">{{ __('Upraviť bicykel :number', ['number' => $bike->inventory_number]) }}</h2>
        <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">
            {{ __('ID, sériové číslo a dátumy sú iba na zobrazenie a pri úprave sa nemenia.') }}
        </p>
        @include('admin.bikes.form', ['formId' => $editFormId, 'restoreForm' => $restoreEditForm])
        @unless ($canUpdateBike)
            <p class="mt-4 text-sm text-amber-700 dark:text-amber-300">{{ __('Uloženie nie je dostupné, pretože serverová akcia zatiaľ neexistuje.') }}</p>
        @endunless
        <div class="mt-6 flex flex-wrap justify-end gap-3">
            <x-secondary-button x-on:click="$dispatch('close-modal', '{{ $editFormId }}')">{{ __('Zrušiť') }}</x-secondary-button>
            <x-primary-button :disabled="! $canUpdateBike" class="disabled:cursor-not-allowed disabled:opacity-50">{{ __('Uložiť zmeny') }}</x-primary-button>
        </div>
    </form>
</x-modal>

<x-modal :name="$deleteModalId" focusable>
    <form method="POST" @if ($canDeleteBike) action="{{ route('admin.bikes.destroy', $bike->id) }}" @else x-on:submit.prevent @endif class="p-6" role="dialog" aria-modal="true" aria-labelledby="{{ $deleteModalId }}-title">
        @csrf
        @method('DELETE')
        <h2 id="{{ $deleteModalId }}-title" class="text-lg font-semibold text-gray-900 dark:text-gray-100">{{ __('Odstrániť bicykel') }}</h2>
        <p class="mt-3 text-sm text-gray-600 dark:text-gray-400">{{ __('Naozaj chcete odstrániť bicykel :number?', ['number' => $bike->inventory_number]) }}</p>
        @unless ($canDeleteBike)
            <p class="mt-4 text-sm text-amber-700 dark:text-amber-300">{{ __('Odstránenie nie je dostupné, pretože serverová akcia zatiaľ neexistuje.') }}</p>
        @endunless
        <div class="mt-6 flex flex-wrap justify-end gap-3">
            <x-secondary-button x-on:click="$dispatch('close-modal', '{{ $deleteModalId }}')">{{ __('Zrušiť') }}</x-secondary-button>
            <x-danger-button :disabled="! $canDeleteBike" class="disabled:cursor-not-allowed disabled:opacity-50">{{ __('Odstrániť bicykel') }}</x-danger-button>
        </div>
    </form>
</x-modal>
