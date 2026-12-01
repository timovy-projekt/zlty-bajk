<?php

namespace App\Http\Controllers;

use App\Http\Requests\IndexRentalApplicationRequest;
use App\Http\Requests\StoreRentalApplicationRequest;
use App\Http\Resources\RentalApplicationResource;
use App\Models\RentalApplication;
use App\Models\User;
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
            $application->status = RentalApplication::STATUS_SUBMITTED;
            $application->submitted_at = now();
            $user->rentalApplications()->save($application);

            return $application;
        });

        return redirect()->route('dashboard', ['tab' => 'applications'])
            ->with('rental-application-status', 'Základná žiadosť č. '.$application->id.' bola uložená. Termín a typ bicykla zatiaľ neboli uložené; rezervácia nevznikla.');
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

    public function show(RentalApplication $rentalApplication): RentalApplicationResource
    {
        Gate::authorize('access-customer-dashboard');

        Gate::authorize('view', $rentalApplication);

        return new RentalApplicationResource(
            $rentalApplication->load(['rental' => fn (HasOne $query): HasOne => $query->withDisplayDetails()]),
        );
    }
}
