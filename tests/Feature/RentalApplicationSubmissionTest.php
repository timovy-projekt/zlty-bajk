<?php

use App\Models\Bike;
use App\Models\RentalApplication;
use App\Models\User;
use App\Models\UserGuardian;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    $this->createRentalApplicationsTable();
    $this->createRentalDetailsTables();
    $this->travelTo(now()->setDate(2026, 12, 1)->setTime(12, 0));

    foreach (['standard', 'junior', 'senior'] as $bikeType) {
        Bike::factory()->create(['bike_type' => $bikeType]);
    }
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function rentalSubmissionData(array $overrides = []): array
{
    return array_replace([
        'start_date' => '2026-12-02',
        'bike_type' => 'standard',
        'id_card' => 'AB123456',
    ], $overrides);
}

test('a verified customer submits the requested rental details without creating a reservation', function (): void {
    $customer = User::factory()->create(['date_of_birth' => '1990-01-15']);
    $otherCustomer = User::factory()->create(['id_number' => 'CD987654']);

    $this->actingAs($customer)
        ->post(route('rental-applications.store'), rentalSubmissionData([
            'user_id' => $otherCustomer->id,
            'status' => 'approved',
            'submitted_at' => '2000-01-01',
            'reviewed_at' => '2026-12-01',
            'reviewed_by' => $otherCustomer->id,
            'notes' => 'Forged review',
            'end_date' => '2099-12-31',
            'ends_at' => '2099-12-31',
        ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('dashboard', ['tab' => 'applications']))
        ->assertSessionHas('rental-application-status', fn (string $message): bool => str_contains($message, 'bola uložená s vybraným termínom a typom bicykla'));

    $application = RentalApplication::query()->sole();

    expect($application->user_id)->toBe($customer->id)
        ->and($application->status)->toBe('submitted')
        ->and($application->submitted_at->toDateTimeString())->toBe(now()->toDateTimeString())
        ->and($application->reviewed_by)->toBeNull()
        ->and($application->reviewed_at)->toBeNull()
        ->and($application->notes)->toBeNull()
        ->and($application->start_date->toDateString())->toBe('2026-12-02')
        ->and($application->end_date->toDateString())->toBe('2027-12-02')
        ->and($application->bike_type)->toBe('standard')
        ->and($application->getAttributes())->not->toHaveKey('ends_at')
        ->and($customer->fresh()->id_number)->toBe('AB123456')
        ->and($otherCustomer->fresh()->id_number)->toBe('CD987654');

    $this->assertDatabaseCount('rentals', 0);
    $this->assertDatabaseCount('payment_requests', 0);
    $this->assertDatabaseCount('payments', 0);

    $this->get(route('dashboard', ['tab' => 'applications']))
        ->assertOk()
        ->assertSee('rezervácia zatiaľ nevznikla')
        ->assertDontSee('Termín a typ bicykla zatiaľ neboli uložené');

    $this->getJson(route('api.v1.rental-applications.index'))
        ->assertOk()
        ->assertJsonPath('data.0.id', $application->id)
        ->assertJsonPath('data.0.start_date', '2026-12-02')
        ->assertJsonPath('data.0.end_date', '2027-12-02')
        ->assertJsonPath('data.0.bike_type', 'standard')
        ->assertJsonPath('data.0.rental', null);
});

test('requested dates are stored with an end exactly 365 days after the start', function (string $startDate, string $endDate): void {
    $customer = User::factory()->create(['date_of_birth' => '1990-01-15']);

    $this->actingAs($customer)
        ->post(route('rental-applications.store'), rentalSubmissionData(['start_date' => $startDate]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('dashboard', ['tab' => 'applications']));

    $this->assertDatabaseHas('rental_applications', [
        'user_id' => $customer->id,
        'bike_type' => 'standard',
        'status' => 'submitted',
    ]);

    $application = $customer->rentalApplications()->sole();

    expect($application->start_date)->toBeInstanceOf(CarbonInterface::class)
        ->and($application->end_date)->toBeInstanceOf(CarbonInterface::class)
        ->and($application->start_date->toDateString())->toBe($startDate)
        ->and($application->end_date->toDateString())->toBe($endDate);

    $this->assertDatabaseCount('rentals', 0);
})->with([
    'starts today' => ['2026-12-01', '2027-12-01'],
    'crosses a leap day' => ['2027-03-01', '2028-02-29'],
    'starts on a leap day' => ['2028-02-29', '2029-02-28'],
    'crosses a leap year end' => ['2027-12-31', '2028-12-30'],
    'latest supported start date' => ['9998-12-31', '9999-12-31'],
]);

test('each supported bike type is stored on the application', function (string $bikeType): void {
    $customer = User::factory()->create(['date_of_birth' => '1990-01-15']);

    $this->actingAs($customer)
        ->post(route('rental-applications.store'), rentalSubmissionData(['bike_type' => $bikeType]))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $this->assertDatabaseHas('rental_applications', [
        'user_id' => $customer->id,
        'bike_type' => $bikeType,
    ]);

    $application = $customer->rentalApplications()->sole();

    expect($application->start_date->toDateString())->toBe('2026-12-02')
        ->and($application->end_date->toDateString())->toBe('2027-12-02');
})->with(['standard', 'junior', 'senior']);

test('a minor submits with an existing guardian and saves both identity numbers', function (): void {
    $guardian = UserGuardian::factory()->create(['id_number' => 'CD000001']);
    $unrelatedGuardian = UserGuardian::factory()->create(['id_number' => 'EF000002']);

    $this->actingAs($guardian->user)
        ->post(route('rental-applications.store'), rentalSubmissionData([
            'guardian_id_card' => 'cd654321',
            'guardian_id' => $unrelatedGuardian->id,
        ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('dashboard', ['tab' => 'applications']));

    expect($guardian->fresh()->id_number)->toBe('cd654321')
        ->and($guardian->user->fresh()->id_number)->toBe('AB123456')
        ->and($unrelatedGuardian->fresh()->id_number)->toBe('EF000002');
    $this->assertDatabaseCount('rental_applications', 1);
    $this->assertDatabaseCount('user_guardians', 2);
});

test('adult applications ignore guardian input and keep any old guardian unchanged', function (): void {
    $guardian = UserGuardian::factory()
        ->for(User::factory()->state(['date_of_birth' => '1990-01-15']))
        ->create(['id_number' => 'CD654321']);

    $this->actingAs($guardian->user)
        ->post(route('rental-applications.store'), rentalSubmissionData(['guardian_id_card' => ['invalid']]))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect($guardian->fresh()->id_number)->toBe('CD654321');
    $this->assertDatabaseCount('rental_applications', 1);
});

test('invalid submission fields create no application or identity changes', function (array $overrides, string $field): void {
    $customer = User::factory()->create(['date_of_birth' => '1990-01-15', 'id_number' => 'ZZ999999']);

    $this->actingAs($customer)
        ->postJson(route('rental-applications.store'), rentalSubmissionData($overrides))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    $this->assertDatabaseCount('rental_applications', 0);
    expect($customer->fresh()->id_number)->toBe('ZZ999999');
})->with([
    'missing date' => [['start_date' => null], 'start_date'],
    'past date' => [['start_date' => '2026-11-30'], 'start_date'],
    'invalid calendar date' => [['start_date' => '2027-02-29'], 'start_date'],
    'date as an array' => [['start_date' => ['2026-12-02']], 'start_date'],
    'year beyond rental storage range' => [['start_date' => '9999-12-31'], 'start_date'],
    'missing bike type' => [['bike_type' => null], 'bike_type'],
    'unknown bike type' => [['bike_type' => 'electric'], 'bike_type'],
    'bike type as an array' => [['bike_type' => ['standard']], 'bike_type'],
    'missing identity number' => [['id_card' => null], 'id_card'],
    'identity number with only digits' => [['id_card' => '12345678'], 'id_card'],
    'identity number with too many letters' => [['id_card' => 'ABC12345'], 'id_card'],
    'identity number with an accented letter' => [['id_card' => 'ÁB123456'], 'id_card'],
    'identity number as an array' => [['id_card' => ['AB123456']], 'id_card'],
]);

test('a minor must provide a valid guardian identity number', function (mixed $identityNumber): void {
    $guardian = UserGuardian::factory()->create(['id_number' => 'CD654321']);

    $this->actingAs($guardian->user)
        ->postJson(route('rental-applications.store'), rentalSubmissionData(['guardian_id_card' => $identityNumber]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('guardian_id_card');

    $this->assertDatabaseCount('rental_applications', 0);
    expect($guardian->fresh()->id_number)->toBe('CD654321')
        ->and($guardian->user->fresh()->id_number)->toBeNull();
})->with([null, '12345678', 'AB12345', [['AB123456']]]);

test('submission checks full birthday boundaries for eligibility and guardian requirements', function (string $birthDate, string $startDate, bool $eligible, bool $needsGuardian): void {
    $customer = User::factory()->create(['date_of_birth' => $birthDate]);
    $guardian = UserGuardian::factory()->for($customer)->create(['id_number' => 'ZZ000001']);
    $response = $this->actingAs($customer)->post(route('rental-applications.store'), rentalSubmissionData([
        'start_date' => $startDate,
        'guardian_id_card' => 'CD654321',
    ]));

    if ($eligible) {
        $response->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseCount('rental_applications', 1);
        expect($guardian->fresh()->id_number)->toBe($needsGuardian ? 'CD654321' : 'ZZ000001');
    } else {
        $response->assertSessionHasErrors('rental_application');
        $this->assertDatabaseCount('rental_applications', 0);
    }
})->with([
    'fifteenth birthday' => ['2011-12-02', '2026-12-02', true, true],
    'day before fifteenth birthday' => ['2011-12-03', '2026-12-02', false, true],
    'eighteenth birthday' => ['2008-12-02', '2026-12-02', true, false],
    'day before eighteenth birthday' => ['2008-12-03', '2026-12-02', true, true],
    'March birthday not reached in leap February' => ['2010-03-01', '2028-02-29', true, true],
    'leap birthday not reached on February 28' => ['2012-02-29', '2027-02-28', false, true],
    'leap birthday reached on March 1' => ['2012-02-29', '2027-03-01', true, true],
]);

test('incomplete customer profiles cannot create a partial guardian or application', function (?string $birthDate): void {
    $customer = User::factory()->create(['date_of_birth' => $birthDate]);

    $this->actingAs($customer)
        ->postJson(route('rental-applications.store'), rentalSubmissionData(['guardian_id_card' => 'CD654321']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('rental_application');

    $this->assertDatabaseCount('rental_applications', 0);
    $this->assertDatabaseCount('user_guardians', 0);
    expect($customer->fresh()->id_number)->toBeNull();
})->with(['missing birth date' => null, 'minor without guardian' => '2010-12-01']);

test('guests must sign in before submitting an application', function (): void {
    $this->post(route('rental-applications.store'), rentalSubmissionData())->assertRedirect(route('login'));
    $this->assertDatabaseCount('rental_applications', 0);
});

test('only active verified customers can submit applications', function (string $state): void {
    $customer = User::factory()->create(['date_of_birth' => '1990-01-15']);

    if ($state === 'admin') {
        $customer->role_id = User::ROLE_ADMIN;
    } elseif ($state === 'inactive') {
        $customer->is_active = false;
    } elseif ($state === 'unverified') {
        $customer->email_verified_at = null;
    } else {
        DB::table('user_roles')->insert(['id' => 3, 'code' => 'other', 'name' => 'Other']);
        $customer->role_id = 3;
    }

    $customer->save();

    $this->actingAs($customer)
        ->postJson(route('rental-applications.store'), rentalSubmissionData())
        ->assertForbidden();

    $this->assertDatabaseCount('rental_applications', 0);
    expect($customer->fresh()->id_number)->toBeNull();
})->with(['admin', 'inactive', 'unverified', 'unknown role']);

test('a failed application insert rolls back both customer and guardian identity changes', function (): void {
    $guardian = UserGuardian::factory()
        ->for(User::factory()->state(['date_of_birth' => '2010-12-01', 'id_number' => 'AA000001']))
        ->create(['id_number' => 'BB000002']);
    $this->actingAs($guardian->user)->withoutExceptionHandling();
    $event = 'eloquent.creating: '.RentalApplication::class;
    Event::listen($event, function (): never {
        throw new RuntimeException('Simulated application insert failure');
    });

    try {
        expect(fn () => $this->post(route('rental-applications.store'), rentalSubmissionData(['guardian_id_card' => 'CD654321'])))
            ->toThrow(RuntimeException::class, 'Simulated application insert failure');
    } finally {
        Event::forget($event);
    }

    $this->assertDatabaseCount('rental_applications', 0);
    expect($guardian->user->fresh()->id_number)->toBe('AA000001')
        ->and($guardian->fresh()->id_number)->toBe('BB000002');
});

test('validation errors return to the existing form with its values and reservation notice', function (): void {
    $customer = User::factory()->create(['date_of_birth' => '1990-01-15']);
    $formUrl = route('dashboard', ['tab' => 'rental']);

    $this->actingAs($customer)->from($formUrl)
        ->post(route('rental-applications.store'), rentalSubmissionData(['id_card' => 'incorrect', 'bike_type' => 'junior']))
        ->assertRedirect($formUrl)
        ->assertSessionHasErrors('id_card')
        ->assertSessionHasInput('start_date', '2026-12-02')
        ->assertSessionHasInput('bike_type', 'junior');

    $this->withCookie(config('session.cookie'), session()->getId())
        ->get($formUrl)
        ->assertOk()
        ->assertSee(route('rental-applications.store'), false)
        ->assertSee('name="_token"', false)
        ->assertSee('Číslo OP musí obsahovať dve písmená a šesť číslic.')
        ->assertSee('Vybraný termín a typ bicykla sa uložia do žiadosti.')
        ->assertSee('Odoslaním žiadosti sa bicykel ešte nerezervuje.')
        ->assertSee('value="incorrect"', false)
        ->assertDontSee('Odosielanie žiadostí zatiaľ nie je dostupné.');
});

test('a customer cannot submit a second pending application', function (): void {
    $customer = User::factory()->create([
        'date_of_birth' => '1990-01-15',
    ]);

    RentalApplication::factory()->for($customer)->create([
        'status' => RentalApplication::STATUS_SUBMITTED,
    ]);

    $this->actingAs($customer)
        ->post(route('rental-applications.store'), rentalSubmissionData())
        ->assertSessionHasErrors('rental_application');

    $this->assertDatabaseCount('rental_applications', 1);

    expect($customer->fresh()->id_number)->toBeNull();
});

test('a customer can submit after a decision', function (string $status): void {
    $customer = User::factory()->create(['date_of_birth' => '1990-01-15']);
    $previous = RentalApplication::factory()->for($customer)->create(['status' => $status]);

    $this->actingAs($customer)
        ->get(route('dashboard', ['tab' => 'rental']))
        ->assertOk()
        ->assertViewHas('hasPendingRentalApplication', false)
        ->assertSee('id="rental-application-form"', false);

    $this->post(route('rental-applications.store'), rentalSubmissionData())
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('dashboard', ['tab' => 'applications']));

    $this->assertDatabaseCount('rental_applications', 2);
    expect($previous->fresh()->status)->toBe($status)
        ->and($customer->rentalApplications()->where('status', RentalApplication::STATUS_SUBMITTED)->count())->toBe(1);
})->with([
    RentalApplication::STATUS_APPROVED,
    RentalApplication::STATUS_REJECTED,
]);

test('another customers pending application does not block the form or submission', function (): void {
    $otherApplication = RentalApplication::factory()->create();
    $customer = User::factory()->create(['date_of_birth' => '1990-01-15']);

    $this->actingAs($customer)
        ->get(route('dashboard', ['tab' => 'rental']))
        ->assertOk()
        ->assertViewHas('hasPendingRentalApplication', false)
        ->assertSee('id="rental-application-form"', false)
        ->assertDontSee($otherApplication->user->email);

    $this->post(route('rental-applications.store'), rentalSubmissionData())
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('dashboard', ['tab' => 'applications']));

    $this->assertDatabaseCount('rental_applications', 2);
    $this->assertDatabaseHas('rental_applications', ['user_id' => $customer->id, 'status' => 'submitted']);
    expect($otherApplication->fresh()->status)->toBe('submitted');
});

test('a pending application replaces the submission form with a waiting notice and an applications link', function (): void {
    $application = RentalApplication::factory()->create();

    $this->actingAs($application->user)
        ->get(route('dashboard', ['tab' => 'rental']))
        ->assertOk()
        ->assertViewHas('hasPendingRentalApplication', true)
        ->assertSee('Už máte nevybavenú žiadosť.')
        ->assertSee('href="'.route('dashboard', ['tab' => 'applications']).'"', false)
        ->assertDontSee('id="rental-application-form"', false)
        ->assertDontSee('name="id_card"', false);
});

test('administrator rejection releases the pending limit and restores the submission form', function (): void {
    $customer = User::factory()->create(['date_of_birth' => '1990-01-15']);
    $application = RentalApplication::factory()->for($customer)->create();
    $admin = User::factory()->admin()->create();

    $this->actingAs($customer)
        ->postJson(route('rental-applications.store'), rentalSubmissionData())
        ->assertUnprocessable()
        ->assertJsonValidationErrors('rental_application');

    $this->actingAs($admin)
        ->patchJson(route('api.v1.admin.rental-applications.reject', $application))
        ->assertOk();

    $this->actingAs($customer)
        ->get(route('dashboard', ['tab' => 'rental']))
        ->assertOk()
        ->assertViewHas('hasPendingRentalApplication', false)
        ->assertSee('id="rental-application-form"', false);

    $this->postJson(route('rental-applications.store'), rentalSubmissionData())
        ->assertRedirect(route('dashboard', ['tab' => 'applications']));

    $this->assertDatabaseCount('rental_applications', 2);
    expect($application->fresh()->status)->toBe('rejected')
        ->and($customer->rentalApplications()->where('status', RentalApplication::STATUS_SUBMITTED)->count())->toBe(1);
});
