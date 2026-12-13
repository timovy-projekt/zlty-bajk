<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\IndexBikeRequest;
use App\Http\Requests\StoreBikeRequest;
use App\Http\Requests\UpdateBikeRequest;
use App\Models\Bike;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class BikeController extends Controller
{
    /**
     * Bicycle statuses available in the database.
     *
     * @var array<string, string>
     */
    public const array STATUSES = [
        'ready' => 'Pripravený',
        'maintenance' => 'V servise',
        'retired' => 'Vyradený',
        'lost' => 'Stratený',
    ];

    /**
     * Page size options available in the bicycle list.
     *
     * @var list<int>
     */
    public const array PER_PAGE_OPTIONS = [10, 20, 50, 100];

    public function store(StoreBikeRequest $request): RedirectResponse
    {
        DB::transaction(function () use ($request): void {
            $this->authorizeCurrentAdministrator($request);
            $bike = new Bike;
            $bike->forceFill($request->validated());
            $bike->save();
        }, 3);

        return redirect()->route('admin.bikes.index')->with('status', 'Bicykel bol pridaný.');
    }

    public function update(UpdateBikeRequest $request, Bike $bike): RedirectResponse
    {
        DB::transaction(function () use ($request, $bike): void {
            $this->authorizeCurrentAdministrator($request);
            $currentBike = Bike::query()->lockForUpdate()->findOrFail($bike->id);

            if ($currentBike->bike_type !== $request->validated('bike_type')
                && $currentBike->rentals()->whereIn('status', ['reserved', 'active', 'overdue'])
                    ->lockForUpdate()->first(['id']) !== null) {
                throw ValidationException::withMessages([
                    'bike_type' => 'Typ bicykla nemožno zmeniť, kým má neukončenú rezerváciu alebo prenájom.',
                ]);
            }

            $currentBike->forceFill($request->validated());
            $currentBike->save();
        }, 3);

        return redirect()->route('admin.bikes.index')->with('status', 'Zmeny bicykla boli uložené.');
    }

    public function destroy(Request $request, Bike $bike): RedirectResponse
    {
        $deleted = DB::transaction(function () use ($request, $bike): bool {
            $this->authorizeCurrentAdministrator($request);
            $currentBike = Bike::query()->lockForUpdate()->findOrFail($bike->id);

            if ($currentBike->rentals()->lockForUpdate()->first(['id']) !== null) {
                return false;
            }

            $currentBike->delete();

            return true;
        }, 3);

        if (! $deleted) {
            $message = 'Bicykel má evidovaný prenájom a nemožno ho odstrániť. Môžete zmeniť jeho stav na vyradený.';

            return redirect()->route('admin.bikes.index')->withErrors(['bike' => $message])->with('status', $message);
        }

        return redirect()->route('admin.bikes.index')->with('status', 'Bicykel bol odstránený.');
    }

    private function authorizeCurrentAdministrator(Request $request): void
    {
        $administrator = User::query()->lockForUpdate()->find($request->user()->id);
        abort_if($administrator === null, 403);
        Gate::forUser($administrator)->authorize('access-admin-dashboard');
        abort_unless($administrator->hasVerifiedEmail(), 403);
    }

    /**
     * Display a searchable, paginated list of bicycles.
     */
    public function index(IndexBikeRequest $request): View
    {
        $search = $request->string('q')->trim()->toString();
        $status = $request->string('status')->toString();
        $perPage = $request->integer('per_page', self::PER_PAGE_OPTIONS[0]);

        if (! in_array($perPage, self::PER_PAGE_OPTIONS, true)) {
            $perPage = self::PER_PAGE_OPTIONS[0];
        }

        $bikes = DB::table('bikes')
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('inventory_number', 'like', "%{$search}%")
                        ->orWhere('serial_number', 'like', "%{$search}%")
                        ->orWhere('model', 'like', "%{$search}%")
                        ->orWhere('notes', 'like', "%{$search}%");

                    if (ctype_digit($search)) {
                        $query->orWhere('id', (int) $search);
                    }
                });
            })
            ->when(array_key_exists($status, self::STATUSES), fn (Builder $query): Builder => $query->where('status', $status))
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();

        return view('admin.bikes.index', [
            'bikes' => $bikes,
            'search' => $search,
            'status' => $status,
            'statuses' => self::STATUSES,
            'perPage' => $perPage,
            'perPageOptions' => self::PER_PAGE_OPTIONS,
        ]);
    }
}
