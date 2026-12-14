<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">
                    {{ __('Administrator dashboard') }}
                </h2>
                <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">Prehľad žiadostí o prenájom bicykla.</p>
            </div>
            <a href="{{ route('profile.edit') }}" class="text-sm underline">{{ __('Manage your profile') }}</a>
        </div>
    </x-slot>

    <div class="py-8" x-data="rentalApplications(@js(route('api.v1.admin.rental-applications.index')))">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            <x-card title="Žiadosti o prenájom" description="Vyberte stav žiadostí, ktoré chcete zobraziť.">
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div>
                        <x-input-label for="application_status" value="Stav žiadosti" />
                        <select id="application_status" x-model="status" @change="load()"
                            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-brand-500 focus:ring-brand-500 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300">
                            <option value="submitted">Nové</option>
                            <option value="">Všetky</option>
                            <option value="approved">Schválené</option>
                            <option value="rejected">Zamietnuté</option>
                            <option value="cancelled">Zrušené</option>
                        </select>
                    </div>
                    <div>
                        <x-input-label for="application_per_page" value="Záznamov na stranu" />
                        <select id="application_per_page" x-model.number="perPage" @change="load()"
                            class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-brand-500 focus:ring-brand-500 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300">
                            <option value="10">10</option>
                            <option value="20">20</option>
                            <option value="50">50</option>
                            <option value="100">100</option>
                        </select>
                    </div>
                </div>
            </x-card>

            <noscript><p class="text-sm text-red-700 dark:text-red-400">Na zobrazenie žiadostí je potrebný JavaScript.</p></noscript>
            @if (session('document-status'))
                <p role="status" class="text-sm text-gray-700 dark:text-gray-300">{{ session('document-status') }}</p>
            @endif
            <p x-cloak x-show="reviewMessage" x-text="reviewMessage" role="status" class="text-sm text-gray-700 dark:text-gray-300"></p>
            <p x-cloak x-show="reviewError" x-text="reviewError" role="alert" class="text-sm text-red-700 dark:text-red-400"></p>
            <p x-cloak x-show="loading" role="status" class="text-sm text-gray-600 dark:text-gray-400">Načítavajú sa žiadosti…</p>
            <div x-cloak x-show="error" role="alert" class="text-sm text-red-700 dark:text-red-400">
                <p x-text="error"></p>
                <button type="button" @click="load()" class="mt-2 underline">Skúsiť znova</button>
            </div>

            <div x-cloak x-show="!loading && !error && meta" class="space-y-4">
                <p class="text-sm text-gray-600 dark:text-gray-400">
                    Celkom: <span x-text="meta?.total"></span>
                </p>
                <template x-if="applications.length === 0">
                    <x-empty-state title="Žiadne žiadosti" description="Pre zvolený stav sa nenašiel žiadny záznam." />
                </template>
                <template x-for="application in applications" :key="application.id">
                    <x-card>
                        <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                            <div>
                                <p class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                    Žiadosť č. <span x-text="application.id"></span>
                                </p>
                                <h3 class="mt-1 text-lg font-semibold text-gray-900 dark:text-gray-100"
                                    x-text="application.customer ? [application.customer.first_name, application.customer.last_name].filter(Boolean).join(' ') : 'Žiadateľ nedostupný'"></h3>
                                <p class="mt-1 text-sm text-gray-600 dark:text-gray-400" x-text="application.customer?.email || 'E-mail nedostupný'"></p>
                            </div>
                            <x-badge><span x-text="statusLabel(application.status)"></span></x-badge>
                        </div>

                        <dl class="mt-5 grid grid-cols-1 gap-4 border-t border-gray-100 pt-5 dark:border-gray-700 sm:grid-cols-2 lg:grid-cols-3">
                            <div>
                                <dt class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Podaná</dt>
                                <dd class="mt-1 text-sm text-gray-900 dark:text-gray-100" x-text="formatDate(application.submitted_at)"></dd>
                            </div>
                            <div>
                                <dt class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Požadovaný termín</dt>
                                <dd class="mt-1 text-sm text-gray-900 dark:text-gray-100" x-text="requestedTermLabel(application)"></dd>
                            </div>
                            <div>
                                <dt class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Požadovaný typ bicykla</dt>
                                <dd class="mt-1 text-sm text-gray-900 dark:text-gray-100" x-text="requestedBikeTypeLabel(application)"></dd>
                            </div>
                            <div>
                                <dt class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Obdobie prenájmu</dt>
                                <dd class="mt-1 text-sm text-gray-900 dark:text-gray-100" x-text="termLabel(application)"></dd>
                            </div>
                            <div>
                                <dt class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Bicykel</dt>
                                <dd class="mt-1 text-sm text-gray-900 dark:text-gray-100" x-text="bikeLabel(application)"></dd>
                            </div>
                            <div>
                                <dt class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Platba</dt>
                                <dd class="mt-1 text-sm text-gray-900 dark:text-gray-100" x-text="paymentLabel(application)"></dd>
                            </div>
                            <div>
                                <dt class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Dátum narodenia zákazníka</dt>
                                <dd class="mt-1 text-sm text-gray-900 dark:text-gray-100" x-text="formatDate(application.review_details?.date_of_birth, false)"></dd>
                            </div>
                            <div>
                                <dt class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Číslo OP zákazníka</dt>
                                <dd class="mt-1 text-sm text-gray-900 dark:text-gray-100" x-text="application.review_details?.id_number || 'Neuvedené'"></dd>
                            </div>
                            <div>
                                <dt class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Stav účtu zákazníka</dt>
                                <dd class="mt-1 text-sm text-gray-900 dark:text-gray-100" x-text="application.review_details?.is_active ? 'Aktívny' : 'Neaktívny'"></dd>
                            </div>
                            <div x-show="application.review_details?.guardian">
                                <dt class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Zákonný zástupca</dt>
                                <dd class="mt-1 text-sm text-gray-900 dark:text-gray-100">
                                    <span x-text="[application.review_details?.guardian?.first_name, application.review_details?.guardian?.last_name].filter(Boolean).join(' ')"></span><br>
                                    Narodenie: <span x-text="formatDate(application.review_details?.guardian?.date_of_birth, false)"></span><br>
                                    Číslo OP: <span x-text="application.review_details?.guardian?.id_number || 'Neuvedené'"></span><br>
                                    <span x-text="application.review_details?.guardian?.email"></span>
                                </dd>
                            </div>
                            <div x-show="application.notes">
                                <dt class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Poznámka</dt>
                                <dd class="mt-1 whitespace-pre-line text-sm text-gray-900 dark:text-gray-100" x-text="application.notes"></dd>
                            </div>
                        </dl>

                        <div class="mt-5 border-t border-gray-100 pt-4 dark:border-gray-700">
                            <div class="flex flex-wrap gap-3">
                                <a x-show="application.rental?.contract_url" :href="application.rental?.contract_url"
                                    target="_blank" rel="noopener noreferrer" class="text-sm font-semibold text-brand-600 hover:text-brand-500 dark:text-brand-500">Nájomná zmluva (PDF)</a>
                                <x-primary-button type="button" :data-csrf-token="csrf_token()" @click="approve(application, $el.dataset.csrfToken)"
                                    x-show="application.status === 'submitted'" class="disabled:cursor-not-allowed disabled:opacity-50"
                                    ::disabled="reviewingId !== null || !application.actions?.approve">Schváliť</x-primary-button>
                                <x-secondary-button type="button" :data-csrf-token="csrf_token()" @click="reject(application, $el.dataset.csrfToken)"
                                    x-show="application.status === 'submitted'" class="disabled:cursor-not-allowed"
                                    ::disabled="reviewingId !== null || !application.actions?.reject">Zamietnuť</x-secondary-button>
                            </div>
                            <p x-show="application.status === 'submitted' && (!application.start_date || !application.end_date || !application.bike_type)"
                                class="mt-2 text-sm text-gray-600 dark:text-gray-400">Žiadosti chýba požadovaný termín alebo typ bicykla, preto ju nemožno schváliť.</p>
                        </div>
                    </x-card>
                </template>
                <nav x-show="meta && meta.last_page > 1" aria-label="Stránkovanie žiadostí" class="flex items-center gap-4">
                    <x-secondary-button type="button" @click="load(meta.current_page - 1)" ::disabled="meta?.current_page <= 1">Predchádzajúca</x-secondary-button>
                    <span class="text-sm text-gray-600 dark:text-gray-400">
                        Strana <span x-text="meta?.current_page"></span> z <span x-text="meta?.last_page"></span>
                    </span>
                    <x-secondary-button type="button" @click="load(meta.current_page + 1)" ::disabled="meta?.current_page >= meta?.last_page">Ďalšia</x-secondary-button>
                </nav>
            </div>
        </div>
    </div>
</x-app-layout>
