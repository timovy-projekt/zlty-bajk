<?php

use App\Models\Bike;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\User;
use App\Models\UserGuardian;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    $this->createRentalApplicationsTable();
    $this->createRentalDetailsTables();
    $this->travelTo(now()->setDate(2026, 12, 1)->setTime(12, 0));
});

/**
 * @param  array<string, mixed>  $attributes
 * @param  array<string, mixed>  $customerAttributes
 */
function approvalApplication(array $attributes = [], array $customerAttributes = []): RentalApplication
{
    return RentalApplication::factory()->for(User::factory()->state(array_replace([
        'date_of_birth' => '1990-01-15',
        'id_number' => 'AB123456',
    ], $customerAttributes)))->create(array_replace([
        'start_date' => '2026-12-02',
        'end_date' => '2027-12-02',
        'bike_type' => 'junior',
        'notes' => 'Original internal note',
    ], $attributes));
}

test('approval automatically chooses the first suitable free bicycle and creates the stored rental atomically', function (): void {
    $admin = User::factory()->admin()->create();
    $application = approvalApplication();
    Bike::factory()->create(['bike_type' => 'standard']);
    Bike::factory()->create(['bike_type' => null]);
    Bike::factory()->create(['bike_type' => 'junior', 'status' => 'maintenance']);
    $occupied = Bike::factory()->create(['bike_type' => 'junior']);
    Rental::factory()->for($occupied)->create(['starts_at' => '2026-12-02', 'ends_at' => '2027-12-02']);
    $chosen = Bike::factory()->create(['bike_type' => 'junior']);
    $otherFree = Bike::factory()->create(['bike_type' => 'junior']);
    $originalCustomer = $application->user->getAttributes();
    $originalBike = $chosen->fresh()->getAttributes();

    $response = $this->actingAs($admin)
        ->patchJson(route('api.v1.admin.rental-applications.approve', $application), [
            'notes' => 'Kontrola dokončená.',
            'bike_id' => $otherFree->id,
            'user_id' => $admin->id,
            'status' => 'rejected',
            'reviewed_by' => $application->user_id,
            'reviewed_at' => '2000-01-01',
            'start_date' => '2099-01-01',
            'end_date' => '2099-02-01',
            'bike_type' => 'standard',
            'rental_status' => 'active',
        ])
        ->assertOk()
        ->assertJsonPath('data.status', 'approved')
        ->assertJsonPath('data.reviewed_by', $admin->id)
        ->assertJsonPath('data.reviewed_at', now()->toIso8601String())
        ->assertJsonPath('data.notes', 'Kontrola dokončená.')
        ->assertJsonPath('data.start_date', '2026-12-02')
        ->assertJsonPath('data.bike_type', 'junior')
        ->assertJsonPath('data.rental.bike.id', $chosen->id)
        ->assertJsonPath('data.rental.status', 'reserved')
        ->assertJsonPath('data.rental.payment_requests', []);

    $rental = Rental::query()->where('application_id', $application->id)->sole();

    expect($rental->user_id)->toBe($application->user_id)
        ->and($rental->bike_id)->toBe($chosen->id)
        ->and($rental->starts_at->toDateTimeString())->toBe('2026-12-02 00:00:00')
        ->and($rental->ends_at->toDateTimeString())->toBe('2027-12-02 00:00:00')
        ->and($rental->handed_over_at)->toBeNull()
        ->and($rental->returned_at)->toBeNull()
        ->and($application->user->fresh()->getAttributes())->toBe($originalCustomer)
        ->and($chosen->fresh()->getAttributes())->toBe($originalBike);
    $response->assertJsonPath('data.rental.contract_url', route('documents.rental.show', $rental));
    expect($response->json('data.actions'))->toBe(['approve' => null, 'reject' => null]);
    $this->assertDatabaseCount('rentals', 2);
    $this->assertDatabaseCount('payment_requests', 0);
    $this->assertDatabaseCount('payments', 0);

    $this->actingAs($application->user)->getJson(route('api.v1.rental-applications.show', $application))
        ->assertOk()->assertJsonPath('data.status', 'approved')
        ->assertJsonPath('data.rental.id', $rental->id)->assertJsonPath('data.actions.cancel', null)
        ->assertJsonMissingPath('data.actions.approve')->assertJsonMissingPath('data.actions.reject');
});

test('approval preserves an omitted note and can explicitly clear it', function (array $payload, ?string $expected): void {
    $application = approvalApplication();
    Bike::factory()->create(['bike_type' => 'junior']);

    $this->actingAs(User::factory()->admin()->create())
        ->patchJson(route('api.v1.admin.rental-applications.approve', $application), $payload)
        ->assertOk()->assertJsonPath('data.notes', $expected);
})->with([
    'omitted' => [[], 'Original internal note'],
    'cleared' => [['notes' => null], null],
]);

test('approval refuses incomplete stale or inconsistent application details without changing the request', function (array $attributes): void {
    $application = approvalApplication($attributes);
    $original = $application->fresh()->getAttributes();
    Bike::factory()->create(['bike_type' => 'junior']);

    $this->actingAs(User::factory()->admin()->create())
        ->patchJson(route('api.v1.admin.rental-applications.approve', $application))
        ->assertConflict();

    expect($application->fresh()->getAttributes())->toBe($original);
    $this->assertDatabaseCount('rentals', 0);
})->with([
    'missing start' => [['start_date' => null]],
    'missing end' => [['end_date' => null]],
    'missing type' => [['bike_type' => null]],
    'past start' => [['start_date' => '2026-11-30', 'end_date' => '2027-11-30']],
    'not 365 days' => [['end_date' => '2027-12-01']],
    'reversed interval' => [['end_date' => '2026-12-01']],
    'future submission time' => [['submitted_at' => '2026-12-02 12:00:00']],
    'already reviewed' => [['reviewed_at' => '2026-12-01 12:00:00']],
    'already approved' => [['status' => 'approved']],
    'already rejected' => [['status' => 'rejected']],
    'already cancelled' => [['status' => 'cancelled']],
]);

test('approval rechecks customer eligibility against the current profile', function (array $attributes): void {
    $application = approvalApplication([], $attributes);
    Bike::factory()->create(['bike_type' => 'junior']);

    $this->actingAs(User::factory()->admin()->create())
        ->patchJson(route('api.v1.admin.rental-applications.approve', $application))
        ->assertConflict();

    expect($application->fresh()->status)->toBe('submitted');
    $this->assertDatabaseCount('rentals', 0);
})->with([
    'inactive' => [['is_active' => false]],
    'unverified' => [['email_verified_at' => null]],
    'not a customer' => [['role_id' => User::ROLE_ADMIN]],
    'missing birth date' => [['date_of_birth' => null]],
    'under fifteen' => [['date_of_birth' => '2011-12-03']],
    'missing customer identity' => [['id_number' => null]],
    'invalid customer identity' => [['id_number' => '12345678']],
    'minor without guardian' => [['date_of_birth' => '2010-12-01']],
]);

test('approval respects full birthdays when requiring guardian identity', function (string $birthDate, bool $guardianNeeded): void {
    $application = approvalApplication([], ['date_of_birth' => $birthDate]);
    $guardian = UserGuardian::factory()->for($application->user)->create(['id_number' => null]);
    Bike::factory()->create(['bike_type' => 'junior']);
    $admin = User::factory()->admin()->create();

    $response = $this->actingAs($admin)->patchJson(route('api.v1.admin.rental-applications.approve', $application));

    if ($guardianNeeded) {
        $response->assertConflict();
        $guardian->id_number = 'CD654321';
        $guardian->save();
        $this->patchJson(route('api.v1.admin.rental-applications.approve', $application))->assertOk();
    } else {
        $response->assertOk();
    }

    $this->assertDatabaseCount('rentals', 1);
})->with([
    'fifteenth birthday' => ['2011-12-02', true],
    'day before eighteenth birthday' => ['2008-12-03', true],
    'eighteenth birthday' => ['2008-12-02', false],
]);

test('only active verified admins can approve requests', function (string $state): void {
    $application = approvalApplication();
    $admin = User::factory()->admin()->create();

    if ($state === 'customer') {
        $admin = $application->user;
    } elseif ($state === 'inactive') {
        $admin->is_active = false;
    } else {
        $admin->email_verified_at = null;
    }

    $admin->save();
    $this->actingAs($admin)->patchJson(route('api.v1.admin.rental-applications.approve', $application))->assertForbidden();
    $this->assertDatabaseCount('rentals', 0);
})->with(['customer', 'inactive', 'unverified']);

test('a later approval cannot take a bicycle already allocated by another decision', function (): void {
    $first = approvalApplication();
    $second = approvalApplication();
    Bike::factory()->create(['bike_type' => 'junior']);
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->patchJson(route('api.v1.admin.rental-applications.approve', $first))->assertOk();
    $this->patchJson(route('api.v1.admin.rental-applications.approve', $second))->assertConflict();

    expect($first->fresh()->status)->toBe('approved')->and($second->fresh()->status)->toBe('submitted');
    $this->assertDatabaseCount('rentals', 1);
});

test('two overlapping requests receive different bicycles when enough are free', function (): void {
    $first = approvalApplication();
    $second = approvalApplication();
    Bike::factory()->count(2)->create(['bike_type' => 'junior']);
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->patchJson(route('api.v1.admin.rental-applications.approve', $first))->assertOk();
    $this->patchJson(route('api.v1.admin.rental-applications.approve', $second))->assertOk();

    expect($first->rental->bike_id)->not->toBe($second->rental->bike_id);
    $this->assertDatabaseCount('rentals', 2);
});

test('adjacent requested intervals can reuse the same bicycle', function (): void {
    $first = approvalApplication();
    $second = approvalApplication(['start_date' => '2027-12-02', 'end_date' => '2028-12-01']);
    $bike = Bike::factory()->create(['bike_type' => 'junior']);
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->patchJson(route('api.v1.admin.rental-applications.approve', $first))->assertOk();
    $this->patchJson(route('api.v1.admin.rental-applications.approve', $second))->assertOk();

    expect($first->rental->bike_id)->toBe($bike->id)->and($second->rental->bike_id)->toBe($bike->id);
    $this->assertDatabaseCount('rentals', 2);
});

test('approval releases the pending limit but a customer cannot receive overlapping rentals', function (): void {
    $first = approvalApplication();
    Bike::factory()->count(2)->create(['bike_type' => 'junior']);
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin)->patchJson(route('api.v1.admin.rental-applications.approve', $first))->assertOk();

    $this->actingAs($first->user)->post(route('rental-applications.store'), [
        'start_date' => '2026-12-02', 'bike_type' => 'junior', 'id_card' => 'AB123456',
    ])->assertSessionHasNoErrors()->assertRedirect();
    $second = $first->user->rentalApplications()->where('status', 'submitted')->sole();

    $this->actingAs($admin)->patchJson(route('api.v1.admin.rental-applications.approve', $second))->assertConflict();
    expect($second->fresh()->status)->toBe('submitted');
    $this->assertDatabaseCount('rentals', 1);
});

test('approval refuses a customers unreturned loan even when it uses another bike type', function (string $status): void {
    $application = approvalApplication();
    $previous = RentalApplication::factory()->for($application->user)->create(['status' => 'approved']);
    Rental::factory()->for($previous, 'application')->create([
        'status' => $status, 'starts_at' => '2026-11-01', 'ends_at' => '2026-11-10',
        'handed_over_at' => '2026-11-01',
    ]);
    Bike::factory()->create(['bike_type' => 'junior']);

    $this->actingAs(User::factory()->admin()->create())
        ->patchJson(route('api.v1.admin.rental-applications.approve', $application))->assertConflict();

    expect($application->fresh()->status)->toBe('submitted');
    $this->assertDatabaseCount('rentals', 1);
})->with(['active', 'overdue']);

test('a customer can apply and be approved again for a nonoverlapping future period', function (): void {
    $first = approvalApplication();
    Bike::factory()->create(['bike_type' => 'junior']);
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin)->patchJson(route('api.v1.admin.rental-applications.approve', $first))->assertOk();

    $this->actingAs($first->user)->post(route('rental-applications.store'), [
        'start_date' => '2027-12-02', 'bike_type' => 'junior', 'id_card' => 'AB123456',
    ])->assertSessionHasNoErrors()->assertRedirect();
    $second = $first->user->rentalApplications()->where('status', 'submitted')->sole();

    $this->actingAs($admin)->patchJson(route('api.v1.admin.rental-applications.approve', $second))->assertOk();
    expect($second->fresh()->status)->toBe('approved')->and($second->rental->bike_id)->toBe($first->rental->bike_id);
    $this->assertDatabaseCount('rentals', 2);
});

test('approval rechecks technical state category and existing calendar occupancy', function (array $bikeAttributes, ?string $rentalStatus): void {
    $application = approvalApplication();
    $bike = Bike::factory()->create($bikeAttributes);

    if ($rentalStatus !== null) {
        Rental::factory()->for($bike)->create([
            'status' => $rentalStatus, 'starts_at' => '2026-11-30',
            'ends_at' => $rentalStatus === 'overdue' ? '2026-11-30 23:00:00' : '2027-12-03',
            'handed_over_at' => $rentalStatus === 'reserved' ? null : '2026-11-30',
        ]);
    }

    $this->actingAs(User::factory()->admin()->create())
        ->patchJson(route('api.v1.admin.rental-applications.approve', $application))->assertConflict();

    expect($application->fresh()->status)->toBe('submitted');
    $this->assertDatabaseCount('rentals', $rentalStatus === null ? 0 : 1);
})->with([
    'maintenance' => [['bike_type' => 'junior', 'status' => 'maintenance'], null],
    'wrong category' => [['bike_type' => 'standard'], null],
    'no category' => [['bike_type' => null], null],
    'reserved' => [['bike_type' => 'junior'], 'reserved'],
    'active' => [['bike_type' => 'junior'], 'active'],
    'overdue' => [['bike_type' => 'junior'], 'overdue'],
]);

test('a repeated approval or rejection cannot overwrite an approval', function (): void {
    $application = approvalApplication();
    Bike::factory()->create(['bike_type' => 'junior']);
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin)->patchJson(route('api.v1.admin.rental-applications.approve', $application))->assertOk();
    $original = $application->fresh()->getAttributes();
    $rental = $application->rental->getAttributes();

    $this->actingAs(User::factory()->admin()->create())
        ->patchJson(route('api.v1.admin.rental-applications.approve', $application), ['notes' => 'Overwrite'])->assertConflict();
    $this->patchJson(route('api.v1.admin.rental-applications.reject', $application))->assertConflict();

    expect($application->fresh()->getAttributes())->toBe($original)
        ->and($application->rental()->sole()->getAttributes())->toBe($rental);
    $this->assertDatabaseCount('rentals', 1);
});

test('an existing rental prevents approval even if the request status is inconsistent', function (): void {
    $application = approvalApplication();
    $rental = Rental::factory()->for($application, 'application')->create();

    $this->actingAs(User::factory()->admin()->create())
        ->patchJson(route('api.v1.admin.rental-applications.approve', $application))->assertConflict();

    expect($application->fresh()->status)->toBe('submitted')->and($rental->fresh()->application_id)->toBe($application->id);
    $this->assertDatabaseCount('rentals', 1);
});

test('a failed rental insert rolls back approval metadata and its note', function (): void {
    $application = approvalApplication();
    $original = $application->fresh()->getAttributes();
    Bike::factory()->create(['bike_type' => 'junior']);
    $this->actingAs(User::factory()->admin()->create())->withoutExceptionHandling();
    $event = 'eloquent.creating: '.Rental::class;
    Event::listen($event, function (): never {
        throw new RuntimeException('Simulated rental insert failure');
    });

    try {
        expect(fn () => $this->patchJson(route('api.v1.admin.rental-applications.approve', $application), ['notes' => 'New note']))
            ->toThrow(RuntimeException::class, 'Simulated rental insert failure');
    } finally {
        Event::forget($event);
    }

    expect($application->fresh()->getAttributes())->toBe($original);
    $this->assertDatabaseCount('rentals', 0);
    $this->assertDatabaseCount('payment_requests', 0);
});

test('approval permissions are rechecked against the current administrator record', function (array $attributes): void {
    $application = approvalApplication();
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    DB::table('users')->where('id', $admin->id)->update($attributes);

    $this->patchJson(route('api.v1.admin.rental-applications.approve', $application))->assertForbidden();
    expect($application->fresh()->status)->toBe('submitted');
    $this->assertDatabaseCount('rentals', 0);
})->with([
    'deactivated' => [['is_active' => false]],
    'role changed' => [['role_id' => User::ROLE_CUSTOMER]],
    'email unverified' => [['email_verified_at' => null]],
]);

test('approval notes must be valid and cannot change the application on validation failure', function (mixed $notes): void {
    $application = approvalApplication();

    $this->actingAs(User::factory()->admin()->create())
        ->patchJson(route('api.v1.admin.rental-applications.approve', $application), ['notes' => $notes])
        ->assertUnprocessable()->assertJsonValidationErrors('notes');

    expect($application->fresh()->status)->toBe('submitted');
    $this->assertDatabaseCount('rentals', 0);
})->with(['array' => [['invalid']], 'too long' => [str_repeat('a', 5001)]]);

test('approval rejects missing or nonnumeric application identifiers', function (string $id): void {
    $this->actingAs(User::factory()->admin()->create())
        ->patchJson(route('api.v1.admin.rental-applications.approve', $id))->assertNotFound();
})->with(['99999', 'invalid']);

test('guests cannot approve applications', function (): void {
    $application = approvalApplication();
    $this->patchJson(route('api.v1.admin.rental-applications.approve', $application))->assertUnauthorized();
    $this->assertDatabaseCount('rentals', 0);
});

test('admin lists and details expose approval only when the pending request has stored details', function (bool $hasDetails, bool $detail): void {
    $application = approvalApplication($hasDetails ? [] : ['start_date' => null, 'end_date' => null, 'bike_type' => null]);
    $routeName = 'api.v1.admin.rental-applications.'.($detail ? 'show' : 'index');
    $path = $detail ? 'data.actions' : 'data.0.actions';

    $response = $this->actingAs(User::factory()->admin()->create())
        ->getJson(route($routeName, $detail ? [$application] : []))->assertOk();

    expect($response->json($path))->toBe([
        'approve' => $hasDetails ? route('api.v1.admin.rental-applications.approve', $application) : null,
        'reject' => route('api.v1.admin.rental-applications.reject', $application),
    ]);
})->with(['complete details' => true, 'legacy missing details' => false])
    ->with(['list' => false, 'detail' => true]);

test('a same-day start can be approved using calendar dates', function (): void {
    $application = approvalApplication(['start_date' => '2026-12-01', 'end_date' => '2027-12-01']);
    Bike::factory()->create(['bike_type' => 'junior']);

    $this->actingAs(User::factory()->admin()->create())
        ->patchJson(route('api.v1.admin.rental-applications.approve', $application))->assertOk();

    expect($application->rental->starts_at->toDateTimeString())->toBe('2026-12-01 00:00:00');
});
