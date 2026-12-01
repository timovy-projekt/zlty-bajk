<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\IndexRentalApplicationRequest;
use App\Http\Requests\RejectRentalApplicationRequest;
use App\Http\Resources\RentalApplicationResource;
use App\Models\RentalApplication;
use App\Models\User;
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

    public function reject(RejectRentalApplicationRequest $request, RentalApplication $rentalApplication): RentalApplicationResource
    {
        $application = DB::transaction(function () use ($request, $rentalApplication): RentalApplication {
            $reviewer = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            $application = RentalApplication::query()->lockForUpdate()->findOrFail($rentalApplication->id);

            Gate::forUser($reviewer)->authorize('review', $application);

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
        });

        return new RentalApplicationResource($application->load($this->reviewRelations()));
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
