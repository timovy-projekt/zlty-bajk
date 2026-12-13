<?php

use App\Models\Bike;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    $this->createBikeTypesTable();
    $this->createRentalApplicationsTable();
    $this->createRentalDetailsTables();
    $this->travelTo(now()->setDate(2026, 12, 13)->setTime(12, 0));
});

test('a customer cancels their pending application and the server records the actor and time', function (): void {
    $application = RentalApplication::factory()->create([
        'start_date' => '2026-12-14',
        'end_date' => '2027-12-14',
        'bike_type' => 'junior',
        'notes' => 'Internal note',
    ]);
    $owner = $application->user;
    $originalOwner = $owner->getAttributes();

    $this->actingAs($owner)
        ->patchJson(route('api.v1.rental-applications.cancel', $application), [
            'status' => 'approved',
            'user_id' => 99999,
            'reviewed_by' => 99999,
            'reviewed_at' => '2000-01-01',
            'notes' => 'Forged internal note',
            'start_date' => '2099-01-01',
            'bike_type' => 'standard',
        ])
        ->assertOk()->assertJsonPath('data.status', 'cancelled')
        ->assertJsonPath('data.user_id', $owner->id)
        ->assertJsonPath('data.reviewed_by', $owner->id)
        ->assertJsonPath('data.reviewed_at', now()->toIso8601String())
        ->assertJsonPath('data.start_date', '2026-12-14')
        ->assertJsonPath('data.end_date', '2027-12-14')
        ->assertJsonPath('data.bike_type', 'junior')
        ->assertJsonPath('data.actions.cancel', null)
        ->assertJsonPath('data.rental', null)
        ->assertJsonMissingPath('data.actions.approve')
        ->assertJsonMissingPath('data.actions.reject')
        ->assertJsonMissingPath('data.notes');

    $this->assertDatabaseHas('rental_applications', [
        'id' => $application->id,
        'status' => 'cancelled',
        'reviewed_by' => $owner->id,
        'reviewed_at' => now()->toDateTimeString(),
        'bike_type' => 'junior',
        'notes' => 'Internal note',
    ]);
    expect($owner->fresh()->getAttributes())->toBe($originalOwner);
    $this->assertDatabaseCount('rental_applications', 1);
    $this->assertDatabaseCount('rentals', 0);
    $this->assertDatabaseCount('payment_requests', 0);
});

test('customer list and detail supply a cancellation action only for eligible applications', function (bool $detail): void {
    $application = RentalApplication::factory()->create();
    $routeName = 'api.v1.rental-applications.'.($detail ? 'show' : 'index');
    $path = $detail ? 'data.actions' : 'data.0.actions';

    $this->actingAs($application->user)
        ->getJson(route($routeName, $detail ? [$application] : []))
        ->assertOk()->assertJsonPath("{$path}.cancel", route('api.v1.rental-applications.cancel', $application))
        ->assertJsonMissingPath("{$path}.approve")->assertJsonMissingPath("{$path}.reject");
})->with(['list' => false, 'detail' => true]);

test('cancellation never reveals or changes another customers application', function (): void {
    $application = RentalApplication::factory()->create();
    $original = $application->fresh()->getAttributes();

    $this->actingAs(User::factory()->create())
        ->patchJson(route('api.v1.rental-applications.cancel', $application))->assertNotFound();

    expect($application->fresh()->getAttributes())->toBe($original);
});

test('a completed decision cannot be overwritten by customer cancellation', function (string $status): void {
    $application = RentalApplication::factory()->create(['status' => $status]);
    $original = $application->fresh()->getAttributes();

    $this->actingAs($application->user)
        ->patchJson(route('api.v1.rental-applications.cancel', $application))->assertConflict();
    $this->getJson(route('api.v1.rental-applications.show', $application))
        ->assertOk()->assertJsonPath('data.actions.cancel', null);

    expect($application->fresh()->getAttributes())->toBe($original);
})->with(['approved', 'rejected', 'cancelled']);

test('inconsistent pending applications cannot be cancelled', function (array $attributes): void {
    $application = RentalApplication::factory()->create($attributes);
    $original = $application->fresh()->getAttributes();

    $this->actingAs($application->user)
        ->patchJson(route('api.v1.rental-applications.cancel', $application))->assertConflict();
    $this->getJson(route('api.v1.rental-applications.show', $application))
        ->assertOk()->assertJsonPath('data.actions.cancel', null);

    expect($application->fresh()->getAttributes())->toBe($original);
})->with([
    'already reviewed' => fn (): array => ['reviewed_at' => now()],
    'recorded reviewer' => fn (): array => ['reviewed_by' => User::factory()->admin()->create()->id],
    'future submission' => fn (): array => ['submitted_at' => now()->addDay()],
]);

test('a pending application with a linked rental cannot be cancelled', function (): void {
    $application = RentalApplication::factory()->create();
    $rental = Rental::factory()->for($application, 'application')->create();
    $originalRental = $rental->fresh()->getAttributes();

    $this->actingAs($application->user)
        ->patchJson(route('api.v1.rental-applications.cancel', $application))->assertConflict();
    $this->getJson(route('api.v1.rental-applications.show', $application))
        ->assertOk()->assertJsonPath('data.actions.cancel', null);

    expect($application->fresh()->status)->toBe('submitted')
        ->and($rental->fresh()->getAttributes())->toBe($originalRental);
});

test('only an active verified customer can cancel a pending application', function (string $account): void {
    $application = RentalApplication::factory()->create();

    if ($account !== 'guest') {
        $customer = $application->user;
        $customer->forceFill(match ($account) {
            'admin' => ['role_id' => User::ROLE_ADMIN],
            'inactive' => ['is_active' => false],
            'unverified' => ['email_verified_at' => null],
        })->save();
        $this->actingAs($customer);
    }

    $this->patch(route('api.v1.rental-applications.cancel', $application))
        ->assertStatus($account === 'guest' ? 401 : 403)
        ->assertHeader('Content-Type', 'application/json');

    expect($application->fresh()->status)->toBe('submitted');
})->with(['guest', 'admin', 'inactive', 'unverified']);

test('cancellation rechecks the current customer account', function (array $changes): void {
    $application = RentalApplication::factory()->create();
    $this->actingAs($application->user);
    DB::table('users')->where('id', $application->user_id)->update($changes);

    $this->patchJson(route('api.v1.rental-applications.cancel', $application))->assertForbidden();

    expect($application->fresh()->status)->toBe('submitted');
})->with([
    'deactivated' => [['is_active' => false]],
    'changed role' => [['role_id' => User::ROLE_ADMIN]],
    'unverified email' => [['email_verified_at' => null]],
]);

test('missing or nonnumeric application ids cannot be cancelled', function (string $id): void {
    $this->actingAs(User::factory()->create())
        ->patchJson(route('api.v1.rental-applications.cancel', $id))->assertNotFound();
})->with(['99999', 'invalid']);

test('repeating cancellation preserves the first recorded actor and time', function (): void {
    $application = RentalApplication::factory()->create();
    $this->actingAs($application->user)
        ->patchJson(route('api.v1.rental-applications.cancel', $application))->assertOk();
    $original = $application->fresh()->getAttributes();
    $this->travel(5)->minutes();

    $this->patchJson(route('api.v1.rental-applications.cancel', $application))->assertConflict();

    expect($application->fresh()->getAttributes())->toBe($original);
});

test('a cancelled request cannot subsequently be approved or rejected', function (): void {
    $application = RentalApplication::factory()->create();
    $this->actingAs($application->user)
        ->patchJson(route('api.v1.rental-applications.cancel', $application))->assertOk();
    $original = $application->fresh()->getAttributes();
    $this->actingAs(User::factory()->admin()->create());

    $this->getJson(route('api.v1.admin.rental-applications.index', ['status' => 'submitted']))
        ->assertOk()->assertJsonCount(0, 'data');
    $this->getJson(route('api.v1.admin.rental-applications.index'))
        ->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $application->id)
        ->assertJsonPath('data.0.status', 'cancelled')
        ->assertJsonPath('data.0.actions.approve', null)
        ->assertJsonPath('data.0.actions.reject', null);
    $this->getJson(route('api.v1.admin.rental-applications.show', $application))
        ->assertOk()->assertJsonPath('data.status', 'cancelled')
        ->assertJsonPath('data.actions.approve', null)
        ->assertJsonPath('data.actions.reject', null);

    $this->patchJson(route('api.v1.admin.rental-applications.approve', $application))->assertConflict();
    $this->patchJson(route('api.v1.admin.rental-applications.reject', $application))->assertConflict();

    expect($application->fresh()->getAttributes())->toBe($original);
    $this->assertDatabaseCount('rentals', 0);
});

test('a customer may submit a new request after cancelling their previous pending one', function (): void {
    $customer = User::factory()->create(['date_of_birth' => '1990-01-15']);
    $application = RentalApplication::factory()->for($customer)->create();
    Bike::factory()->create(['bike_type' => 'junior']);

    $this->actingAs($customer)
        ->patchJson(route('api.v1.rental-applications.cancel', $application))->assertOk();
    $this->post(route('rental-applications.store'), [
        'start_date' => '2026-12-14',
        'bike_type' => 'junior',
        'id_card' => 'AB123456',
    ])->assertRedirect(route('dashboard', ['tab' => 'applications']))->assertSessionHasNoErrors();

    expect($application->fresh()->status)->toBe('cancelled')
        ->and($customer->rentalApplications()->where('status', 'submitted')->count())->toBe(1);
    $this->assertDatabaseCount('rental_applications', 2);
    $this->assertDatabaseCount('rentals', 0);
});

test('a failed cancellation save leaves the application unchanged', function (): void {
    $application = RentalApplication::factory()->create();
    $original = $application->fresh()->getAttributes();
    $this->actingAs($application->user)->withoutExceptionHandling();
    $event = 'eloquent.updating: '.RentalApplication::class;
    Event::listen($event, function (): never {
        throw new RuntimeException('Simulated cancellation save failure');
    });

    try {
        expect(fn () => $this->patchJson(route('api.v1.rental-applications.cancel', $application)))
            ->toThrow(RuntimeException::class, 'Simulated cancellation save failure');
    } finally {
        Event::forget($event);
    }

    expect($application->fresh()->getAttributes())->toBe($original);
});
