<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\ApproveRentalApplicationRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Requests\IndexRentalApplicationRequest;
use App\Http\Requests\RejectRentalApplicationRequest;
use App\Http\Resources\RentalApplicationResource;
use App\Models\Bike;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class RentalApplicationController extends Controller
{
    public function index(IndexRentalApplicationRequest $request): AnonymousResourceCollection
    {
        Gate::authorize('access-admin-dashboard');

        $applications = RentalApplication::query()
            ->with($this->reviewRelations())
            ->when($request->validated('status'), fn (Builder $query, string $status): Builder => $query->where('status', $status))
            ->orderByDesc('submitted_at')
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 20))
            ->appends($request->safe()->only(['status', 'per_page']));

        return RentalApplicationResource::collection($applications);
    }

    public function show(RentalApplication $rentalApplication): RentalApplicationResource
    {
        Gate::authorize('access-admin-dashboard');
        Gate::authorize('view', $rentalApplication);

        return new RentalApplicationResource(
            $rentalApplication->load($this->reviewRelations()),
        );
    }

    /**
     * Lock users and candidate bicycles in ID order, then inspect rentals with
     * a locking read rather than the earlier transaction snapshot.
     */
    public function approve(ApproveRentalApplicationRequest $request, RentalApplication $rentalApplication): RentalApplicationResource
    {
        $application = DB::transaction(function () use ($request, $rentalApplication): RentalApplication {
            $users = User::query()->whereKey([$request->user()->id, $rentalApplication->user_id])
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $reviewer = $users->get($request->user()->id);
            abort_if($reviewer === null, 403);

            $application = RentalApplication::query()->lockForUpdate()->findOrFail($rentalApplication->id);
            Gate::forUser($reviewer)->authorize('review', $application);

            abort_if($application->user_id !== $rentalApplication->user_id, 409, 'Údaje žiadosti sa zmenili. Obnovte zoznam žiadostí.');
            abort_if(
                $application->status !== RentalApplication::STATUS_SUBMITTED
                    || $application->reviewed_at !== null || $application->reviewed_by !== null
                    || $application->rental()->exists(),
                409,
                'Žiadosť už bola posúdená alebo má vytvorený prenájom. Obnovte zoznam žiadostí.',
            );
            abort_if($application->submitted_at->isFuture(), 409, 'Dátum podania žiadosti je v budúcnosti. Žiadosť zatiaľ nemožno posúdiť.');

            $startDate = $application->start_date?->toImmutable();
            $endDate = $application->end_date?->toImmutable();
            abort_if(
                $startDate === null || $endDate === null || $application->bike_type === null
                    || $startDate->lt(today()) || $startDate->year > 9998
                    || ! $endDate->equalTo($startDate->addDays(365)),
                409,
                'Žiadosť nemá platný budúci alebo dnešný termín na 365 dní a typ bicykla. Nie je možné ju schváliť.',
            );

            $customer = $users->get($application->user_id);
            abort_if($customer === null, 409, 'Zákazník žiadosti nie je dostupný.');
            $this->ensureCustomerCanRent($customer, $startDate);

            $bikes = Bike::query()->where('status', 'ready')->where('bike_type', $application->bike_type)
                ->orderBy('id')->lockForUpdate()->get(['id']);
            abort_if($bikes->isEmpty(), 409, 'Pre zvolený typ a termín už nie je dostupný voľný bicykel.');

            $blockingRentals = Rental::query()
                ->where(fn (Builder $query): Builder => $query
                    ->where('user_id', $customer->id)->orWhereIn('bike_id', $bikes->modelKeys()))
                ->blockingPeriod($startDate, $endDate)->orderBy('id')->lockForUpdate()
                ->get(['id', 'user_id', 'bike_id']);
            abort_if($blockingRentals->contains('user_id', $customer->id), 409, 'Zákazník už má prenájom v požadovanom termíne alebo nevrátený bicykel po termíne.');

            $occupiedBikeIds = $blockingRentals->pluck('bike_id')->all();
            $bike = $bikes->first(fn (Bike $candidate): bool => ! in_array($candidate->id, $occupiedBikeIds, true));
            abort_if($bike === null, 409, 'Pre zvolený typ a termín už nie je dostupný voľný bicykel.');

            $application->status = RentalApplication::STATUS_APPROVED;
            $application->reviewed_by = $reviewer->id;
            $application->reviewed_at = now();
            $validated = $request->validated();

            if (array_key_exists('notes', $validated)) {
                $application->notes = $validated['notes'];
            }

            $application->save();

            $rental = new Rental;
            $rental->application_id = $application->id;
            $rental->user_id = $customer->id;
            $rental->bike_id = $bike->id;
            $rental->status = 'reserved';
            $rental->starts_at = $startDate;
            $rental->ends_at = $endDate;
            $rental->save();

            return $application;
        }, 3);

        return new RentalApplicationResource($application->load($this->reviewRelations()));
    }

    public function reject(RejectRentalApplicationRequest $request, RentalApplication $rentalApplication): RentalApplicationResource
    {
        $application = DB::transaction(function () use ($request, $rentalApplication): RentalApplication {
            $users = User::query()->whereKey([$request->user()->id, $rentalApplication->user_id])
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $reviewer = $users->get($request->user()->id);
            abort_if($reviewer === null, 403);
            $application = RentalApplication::query()->lockForUpdate()->findOrFail($rentalApplication->id);

            Gate::forUser($reviewer)->authorize('review', $application);
            abort_if($application->user_id !== $rentalApplication->user_id, 409, 'Údaje žiadosti sa zmenili. Obnovte zoznam žiadostí.');

            abort_if(
                $application->status !== RentalApplication::STATUS_SUBMITTED
                    || $application->reviewed_at !== null || $application->reviewed_by !== null
                    || $application->rental()->exists(),
                409,
                'Žiadosť už bola posúdená alebo má vytvorený prenájom. Obnovte zoznam žiadostí.',
            );
            abort_if($application->submitted_at->isFuture(), 409, 'Dátum podania žiadosti je v budúcnosti. Žiadosť zatiaľ nemožno posúdiť.');

            $application->status = RentalApplication::STATUS_REJECTED;
            $application->reviewed_at = now();
            $application->reviewed_by = $reviewer->id;

            $validated = $request->validated();

            if (array_key_exists('notes', $validated)) {
                $application->notes = $validated['notes'];
            }

            $application->save();

            return $application;
        }, 3);

        return new RentalApplicationResource($application->load($this->reviewRelations()));
    }

    private function ensureCustomerCanRent(User $customer, CarbonImmutable $startDate): void
    {
        abort_unless($customer->isCustomer() && $customer->is_active && $customer->hasVerifiedEmail(), 409, 'Zákazník musí mať aktívny zákaznícky účet s overeným e-mailom.');
        $birthDate = $customer->date_of_birth;
        abort_if($birthDate === null || $birthDate->gt($startDate->subYearsNoOverflow(RegisterRequest::MINIMUM_AGE)), 409, 'Zákazník nemá platný dátum narodenia alebo ku dňu začiatku prenájmu nemá aspoň 15 rokov.');
        abort_unless(is_string($customer->id_number) && preg_match('/\A[A-Za-z]{2}[0-9]{6}\z/', $customer->id_number) === 1, 409, 'V profile zákazníka chýba platné číslo OP.');

        if ($birthDate->gt($startDate->subYearsNoOverflow(RegisterRequest::ADULT_AGE))) {
            $guardian = $customer->guardian()->lockForUpdate()->first();
            abort_if($guardian === null || $guardian->date_of_birth === null || $guardian->date_of_birth->gt(today()), 409, 'V profile chýbajú platné údaje zákonného zástupcu.');
            abort_unless(is_string($guardian->id_number) && preg_match('/\A[A-Za-z]{2}[0-9]{6}\z/', $guardian->id_number) === 1, 409, 'V profile zákonného zástupcu chýba platné číslo OP.');
        }
    }

    /** @return array{0: string, 1: string, rental: Closure(HasOne): HasOne} */
    private function reviewRelations(): array
    {
        return [
            'user:id,first_name,last_name,email,date_of_birth,id_number,phone,is_active,email_verified_at',
            'user.guardian:id,user_id,first_name,last_name,date_of_birth,id_number,email,phone',
            'rental' => fn (HasOne $query): HasOne => $query->withDisplayDetails(),
        ];
    }
}
