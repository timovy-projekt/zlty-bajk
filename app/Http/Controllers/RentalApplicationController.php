<?php

namespace App\Http\Controllers;

use App\Http\Requests\CancelRentalApplicationRequest;
use App\Http\Requests\IndexRentalApplicationRequest;
use App\Http\Requests\StoreRentalApplicationRequest;
use App\Http\Resources\RentalApplicationResource;
use App\Models\Bike;
use App\Models\RentalApplication;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class RentalApplicationController extends Controller
{
    public function store(StoreRentalApplicationRequest $request): RedirectResponse
    {
        $application = DB::transaction(function () use ($request): RentalApplication {
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);

            Gate::forUser($user)->authorize('create', RentalApplication::class);

            $hasPendingRentalApplication = $user->rentalApplications()
                ->where('status', RentalApplication::STATUS_SUBMITTED)
                ->exists();

            if ($hasPendingRentalApplication) {
                throw ValidationException::withMessages([
                    'rental_application' => 'Už máte jednu nevybavenú žiadosť. Počkajte na rozhodnutie administrátora.',
                ]);
            }

            $startDate = CarbonImmutable::createFromFormat('!Y-m-d', $request->validated('start_date'));
            $endDate = $startDate->addDays(365);

            if (! Bike::query()->availableForRental($request->validated('bike_type'), $startDate, $endDate)->exists()) {
                throw ValidationException::withMessages([
                    'bike_type' => 'Pre zvolený typ a termín momentálne nie je dostupný voľný bicykel. Vyberte iný typ alebo termín.',
                ]);
            }

            $user->id_number = $request->validated('id_card');
            $user->save();

            if ($request->requiresGuardian()) {
                $guardian = $user->guardian()->lockForUpdate()->first();

                if ($guardian === null) {
                    throw ValidationException::withMessages([
                        'rental_application' => 'V profile chýbajú údaje zákonného zástupcu.',
                    ]);
                }

                $guardian->id_number = $request->validated('guardian_id_card');
                $guardian->save();
            }

            $application = new RentalApplication;
            $application->start_date = $startDate;
            $application->end_date = $endDate;
            $application->bike_type = $request->validated('bike_type');
            $application->status = RentalApplication::STATUS_SUBMITTED;
            $application->submitted_at = now();
            $user->rentalApplications()->save($application);

            return $application;
        });

        return redirect()->route('dashboard', ['tab' => 'applications'])
            ->with('rental-application-status', 'Žiadosť č. '.$application->id.' bola uložená s vybraným termínom a typom bicykla. Čaká na posúdenie administrátorom; rezervácia zatiaľ nevznikla.');
    }

    public function index(IndexRentalApplicationRequest $request): AnonymousResourceCollection
    {
        Gate::authorize('access-customer-dashboard');

        $applications = $request->user()->rentalApplications()
            ->with(['rental' => fn (HasOne $query): HasOne => $query->withDisplayDetails()])
            ->when($request->validated('status'), fn (Builder $query, string $status): Builder => $query->where('status', $status))
            ->orderByDesc('submitted_at')
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 20))
            ->appends($request->safe()->only(['status', 'per_page']));

        return RentalApplicationResource::collection($applications);
    }

    public function cancel(CancelRentalApplicationRequest $request, RentalApplication $rentalApplication): RentalApplicationResource
    {
        $application = DB::transaction(function () use ($request, $rentalApplication): RentalApplication {
            $customer = User::query()->lockForUpdate()->find($request->user()->id);
            abort_if($customer === null, 403);
            $application = RentalApplication::query()->lockForUpdate()->findOrFail($rentalApplication->id);

            Gate::forUser($customer)->authorize('cancel', $application);
            abort_if(
                $application->status !== RentalApplication::STATUS_SUBMITTED
                    || $application->reviewed_at !== null || $application->reviewed_by !== null
                    || $application->rental()->exists(),
                409,
                'Žiadosť už bola vybavená alebo má vytvorený prenájom. Nie je možné ju zrušiť.',
            );
            abort_if($application->submitted_at->isFuture(), 409, 'Dátum podania žiadosti je v budúcnosti. Žiadosť zatiaľ nemožno zrušiť.');

            $application->status = RentalApplication::STATUS_CANCELLED;
            $application->reviewed_at = now();
            $application->reviewed_by = $customer->id;
            $application->save();

            return $application;
        }, 3);

        return new RentalApplicationResource(
            $application->load(['rental' => fn (HasOne $query): HasOne => $query->withDisplayDetails()]),
        );
    }

    public function show(RentalApplication $rentalApplication): RentalApplicationResource
    {
        Gate::authorize('access-customer-dashboard');

        Gate::authorize('view', $rentalApplication);

        return new RentalApplicationResource(
            $rentalApplication->load(['rental' => fn (HasOne $query): HasOne => $query->withDisplayDetails()]),
        );
    }
}
