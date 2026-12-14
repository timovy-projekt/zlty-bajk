<?php

use App\Models\Bike;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\User;
use App\Models\UserGuardian;

beforeEach(function (): void {
    $this->createRentalApplicationsTable();
    $this->createRentalDetailsTables();
    $this->travelTo(now()->setDate(2026, 12, 1)->setTime(12, 0));
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function availabilitySubmissionData(array $overrides = []): array
{
    return array_replace([
        'start_date' => '2026-12-02',
        'bike_type' => 'standard',
        'id_card' => 'AB123456',
    ], $overrides);
}

test('submission is rejected when no ready bicycle has the requested category', function (?array $bikeAttributes): void {
    $customer = User::factory()->create(['date_of_birth' => '1990-01-15', 'id_number' => 'AA000001']);

    if ($bikeAttributes !== null) {
        Bike::factory()->create($bikeAttributes);
    }

    $this->actingAs($customer)
        ->postJson(route('rental-applications.store'), availabilitySubmissionData())
        ->assertUnprocessable()
        ->assertJsonValidationErrors('bike_type');

    $this->assertDatabaseCount('rental_applications', 0);
    $this->assertDatabaseCount('rentals', 0);
    expect($customer->fresh()->id_number)->toBe('AA000001');
})->with([
    'empty fleet' => [null],
    'unclassified bicycle despite its model' => [['bike_type' => null, 'model' => 'Standard Classic']],
    'different category' => [['bike_type' => 'junior']],
    'maintenance' => [['bike_type' => 'standard', 'status' => 'maintenance']],
    'retired' => [['bike_type' => 'standard', 'status' => 'retired']],
    'lost' => [['bike_type' => 'standard', 'status' => 'lost']],
]);

test('a free categorized bicycle permits submission without assigning or reserving it', function (string $bikeType): void {
    $customer = User::factory()->create(['date_of_birth' => '1990-01-15']);
    $bike = Bike::factory()->create(['bike_type' => $bikeType, 'model' => null]);
    $originalBike = $bike->fresh()->getAttributes();

    $this->actingAs($customer)
        ->post(route('rental-applications.store'), availabilitySubmissionData(['bike_type' => $bikeType]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('dashboard', ['tab' => 'applications']));

    $this->assertDatabaseHas('rental_applications', ['user_id' => $customer->id, 'status' => 'submitted', 'bike_type' => $bikeType]);
    $this->assertDatabaseCount('rentals', 0);
    $this->assertDatabaseCount('payment_requests', 0);
    expect($bike->fresh()->getAttributes())->toBe($originalBike);
})->with(['standard', 'junior', 'senior']);

test('occupying rental statuses block an overlapping request', function (string $status): void {
    $customer = User::factory()->create(['date_of_birth' => '1990-01-15', 'id_number' => 'AA000001']);
    $bike = Bike::factory()->create(['bike_type' => 'standard']);
    $rental = Rental::factory()->for($bike)->create([
        'status' => $status,
        'starts_at' => '2026-11-30 10:00:00',
        'ends_at' => '2026-12-03 10:00:00',
        'handed_over_at' => $status === 'reserved' ? null : '2026-11-30 10:00:00',
    ]);
    $originalRental = $rental->fresh()->getAttributes();

    $this->actingAs($customer)
        ->postJson(route('rental-applications.store'), availabilitySubmissionData())
        ->assertUnprocessable()
        ->assertJsonValidationErrors('bike_type');

    $this->assertDatabaseCount('rental_applications', 1);
    expect($customer->fresh()->id_number)->toBe('AA000001')
        ->and($rental->fresh()->getAttributes())->toBe($originalRental);
})->with(['reserved', 'active', 'overdue']);

test('all overlapping interval shapes prevent submission', function (string $startsAt, string $endsAt): void {
    $customer = User::factory()->create(['date_of_birth' => '1990-01-15']);
    $bike = Bike::factory()->create(['bike_type' => 'standard']);
    Rental::factory()->for($bike)->create(['starts_at' => $startsAt, 'ends_at' => $endsAt]);

    $this->actingAs($customer)
        ->postJson(route('rental-applications.store'), availabilitySubmissionData(['end_date' => '2026-12-03']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('bike_type');

    $this->assertDatabaseCount('rental_applications', 1);
})->with([
    'same interval' => ['2026-12-02 00:00:00', '2027-12-02 00:00:00'],
    'inside requested interval' => ['2026-12-10 10:00:00', '2026-12-20 10:00:00'],
    'overlaps the requested beginning' => ['2026-11-30 10:00:00', '2026-12-03 10:00:00'],
    'overlaps the requested end' => ['2027-12-01 10:00:00', '2027-12-03 10:00:00'],
    'covers requested interval' => ['2026-11-30 10:00:00', '2027-12-03 10:00:00'],
]);

test('adjacent and separate reservations do not block the requested interval', function (string $startsAt, string $endsAt): void {
    $customer = User::factory()->create(['date_of_birth' => '1990-01-15']);
    $bike = Bike::factory()->create(['bike_type' => 'standard']);
    Rental::factory()->for($bike)->create(['starts_at' => $startsAt, 'ends_at' => $endsAt]);

    $this->actingAs($customer)
        ->post(route('rental-applications.store'), availabilitySubmissionData())
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $this->assertDatabaseCount('rental_applications', 2);
    $this->assertDatabaseCount('rentals', 1);
})->with([
    'ends exactly at requested start' => ['2026-11-30 00:00:00', '2026-12-02 00:00:00'],
    'starts exactly at requested end' => ['2027-12-02 00:00:00', '2027-12-10 00:00:00'],
    'ends earlier' => ['2026-11-29 10:00:00', '2026-11-30 10:00:00'],
    'starts later' => ['2027-12-03 10:00:00', '2027-12-10 10:00:00'],
]);

test('closed and cancelled rentals do not occupy a bicycle', function (string $status): void {
    $customer = User::factory()->create(['date_of_birth' => '1990-01-15']);
    $bike = Bike::factory()->create(['bike_type' => 'standard']);
    Rental::factory()->for($bike)->create([
        'status' => $status,
        'starts_at' => '2026-11-30 00:00:00',
        'ends_at' => '2027-12-03 00:00:00',
        'handed_over_at' => $status === 'closed' ? '2026-11-30 10:00:00' : null,
        'returned_at' => $status === 'closed' ? '2026-12-01 10:00:00' : null,
    ]);

    $this->actingAs($customer)
        ->post(route('rental-applications.store'), availabilitySubmissionData())
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $this->assertDatabaseCount('rental_applications', 2);
    $this->assertDatabaseCount('rentals', 1);
})->with(['closed', 'cancelled']);

test('one available bicycle is sufficient even when another of the same type is occupied', function (string $busyStatus): void {
    $customer = User::factory()->create(['date_of_birth' => '1990-01-15']);
    $busyBike = Bike::factory()->create(['bike_type' => 'standard']);
    Rental::factory()->for($busyBike)->create(['status' => $busyStatus, 'starts_at' => '2026-12-02', 'ends_at' => '2027-12-02']);
    Bike::factory()->create(['bike_type' => 'standard']);

    $this->actingAs($customer)
        ->post(route('rental-applications.store'), availabilitySubmissionData())
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $this->assertDatabaseCount('rental_applications', 2);
    $this->assertDatabaseCount('rentals', 1);
})->with(['reserved', 'overdue']);

test('an unreturned bicycle past its planned end blocks requests until it is returned', function (string $status, string $endsAt): void {
    $customer = User::factory()->create(['date_of_birth' => '1990-01-15']);
    $bike = Bike::factory()->create(['bike_type' => 'standard']);
    Rental::factory()->for($bike)->create([
        'status' => $status,
        'starts_at' => '2026-11-20 10:00:00',
        'ends_at' => $endsAt,
        'handed_over_at' => '2026-11-20 10:00:00',
    ]);

    $this->actingAs($customer)
        ->postJson(route('rental-applications.store'), availabilitySubmissionData())
        ->assertUnprocessable()
        ->assertJsonValidationErrors('bike_type');

    $this->assertDatabaseCount('rental_applications', 1);
})->with([
    'overdue with a past planned end' => ['overdue', '2026-11-25 10:00:00'],
    'active with a past planned end' => ['active', '2026-11-25 10:00:00'],
    'active ending exactly now' => ['active', '2026-12-01 12:00:00'],
]);

test('an active rental scheduled to end before the requested period permits a future request', function (): void {
    $customer = User::factory()->create(['date_of_birth' => '1990-01-15']);
    $bike = Bike::factory()->create(['bike_type' => 'standard']);
    Rental::factory()->for($bike)->create([
        'status' => 'active',
        'starts_at' => '2026-11-30 10:00:00',
        'ends_at' => '2026-12-02 00:00:00',
        'handed_over_at' => '2026-11-30 10:00:00',
    ]);

    $this->actingAs($customer)
        ->post(route('rental-applications.store'), availabilitySubmissionData())
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $this->assertDatabaseCount('rental_applications', 2);
    $this->assertDatabaseCount('rentals', 1);
});

test('a free bicycle of another type cannot replace an occupied requested type', function (): void {
    $customer = User::factory()->create(['date_of_birth' => '1990-01-15']);
    $busyBike = Bike::factory()->create(['bike_type' => 'standard']);
    Rental::factory()->for($busyBike)->create(['starts_at' => '2026-12-02', 'ends_at' => '2027-12-02']);
    Bike::factory()->create(['bike_type' => 'junior']);

    $this->actingAs($customer)
        ->postJson(route('rental-applications.store'), availabilitySubmissionData())
        ->assertUnprocessable()
        ->assertJsonValidationErrors('bike_type');

    $this->assertDatabaseCount('rental_applications', 1);
});

test('another customers pending application does not reserve the bicycle', function (): void {
    $customer = User::factory()->create(['date_of_birth' => '1990-01-15']);
    Bike::factory()->create(['bike_type' => 'standard']);
    RentalApplication::factory()->create(['start_date' => '2026-12-02', 'end_date' => '2027-12-02', 'bike_type' => 'standard']);

    $this->actingAs($customer)
        ->post(route('rental-applications.store'), availabilitySubmissionData())
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $this->assertDatabaseCount('rental_applications', 2);
    $this->assertDatabaseCount('rentals', 0);
});

test('unavailability leaves both customer and guardian identity numbers unchanged', function (): void {
    $guardian = UserGuardian::factory()
        ->for(User::factory()->state(['date_of_birth' => '2010-12-01', 'id_number' => 'AA000001']))
        ->create(['id_number' => 'CD000001']);

    $this->actingAs($guardian->user)
        ->postJson(route('rental-applications.store'), availabilitySubmissionData(['guardian_id_card' => 'EF654321']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('bike_type');

    $this->assertDatabaseCount('rental_applications', 0);
    expect($guardian->fresh()->id_number)->toBe('CD000001')
        ->and($guardian->user->fresh()->id_number)->toBe('AA000001');
});

test('availability is checked on submission and its error preserves the form values', function (): void {
    $customer = User::factory()->create(['date_of_birth' => '1990-01-15']);
    $bike = Bike::factory()->create(['bike_type' => 'junior']);
    $formUrl = route('dashboard', ['tab' => 'rental']);
    $this->actingAs($customer)->get($formUrl)->assertOk();
    $bike->status = 'maintenance';
    $bike->save();

    $this->from($formUrl)
        ->post(route('rental-applications.store'), availabilitySubmissionData(['bike_type' => 'junior']))
        ->assertRedirect($formUrl)
        ->assertSessionHasErrors('bike_type')
        ->assertSessionHasInput('start_date', '2026-12-02')
        ->assertSessionHasInput('bike_type', 'junior');

    $this->withCookie(config('session.cookie'), session()->getId())
        ->get($formUrl)
        ->assertOk()
        ->assertSee('Pre zvolený typ a termín momentálne nie je dostupný voľný bicykel.');

    $this->assertDatabaseCount('rental_applications', 0);
});
