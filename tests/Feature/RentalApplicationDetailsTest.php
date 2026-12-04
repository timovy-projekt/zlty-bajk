<?php

use App\Models\Bike;
use App\Models\Payment;
use App\Models\PaymentRequest;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\User;

beforeEach(function (): void {
    $this->createRentalApplicationsTable();
    $this->createRentalDetailsTables();
});

test('application lists and details return requested dates and bike type before approval', function (bool $administrator, bool $detail): void {
    $application = RentalApplication::factory()->create([
        'start_date' => '2026-12-02',
        'end_date' => '2027-12-02',
        'bike_type' => 'junior',
    ]);
    $user = $administrator ? User::factory()->admin()->create() : $application->user;
    $routeName = 'api.v1.'.($administrator ? 'admin.' : '').'rental-applications.'.($detail ? 'show' : 'index');
    $path = $detail ? 'data' : 'data.0';
    $originalAttributes = $application->fresh()->getAttributes();

    $this->actingAs($user)
        ->getJson(route($routeName, $detail ? [$application] : []))
        ->assertOk()
        ->assertJsonPath("{$path}.status", 'submitted')
        ->assertJsonPath("{$path}.start_date", '2026-12-02')
        ->assertJsonPath("{$path}.end_date", '2027-12-02')
        ->assertJsonPath("{$path}.bike_type", 'junior')
        ->assertJsonPath("{$path}.rental", null);

    expect($application->fresh()->getAttributes())->toBe($originalAttributes);
})->with([
    'customer list' => [false, false],
    'customer detail' => [false, true],
    'administrator list' => [true, false],
    'administrator detail' => [true, true],
]);

test('requested application dates remain separate from the resulting rental dates', function (bool $administrator): void {
    $application = RentalApplication::factory()
        ->for(User::factory()->admin(), 'reviewer')
        ->create([
            'status' => RentalApplication::STATUS_APPROVED,
            'reviewed_at' => now(),
            'start_date' => '2026-12-02',
            'end_date' => '2027-12-02',
            'bike_type' => 'senior',
        ]);
    $rental = Rental::factory()->for($application, 'application')->create([
        'starts_at' => '2026-12-03 10:00:00',
        'ends_at' => '2027-12-03 10:00:00',
    ]);
    $user = $administrator ? User::factory()->admin()->create() : $application->user;
    $routeName = 'api.v1.'.($administrator ? 'admin.' : '').'rental-applications.show';

    $this->actingAs($user)
        ->getJson(route($routeName, $application))
        ->assertOk()
        ->assertJsonPath('data.start_date', '2026-12-02')
        ->assertJsonPath('data.end_date', '2027-12-02')
        ->assertJsonPath('data.bike_type', 'senior')
        ->assertJsonPath('data.rental.starts_at', $rental->starts_at->toIso8601String())
        ->assertJsonPath('data.rental.ends_at', $rental->ends_at->toIso8601String());
})->with(['customer' => false, 'administrator' => true]);

test('application lists and details return the linked rental bike and all payment requests', function (bool $administrator, bool $detail): void {
    $rental = Rental::factory()->for(Bike::factory()->state([
        'serial_number' => 'PRIVATE-SERIAL',
        'notes' => 'Private bicycle note',
    ]))->create(['notes' => 'Private rental note']);
    $deposit = PaymentRequest::factory()->for($rental)->create([
        'type' => 'deposit',
        'amount' => '50.00',
        'payment_reference' => '0000000123',
        'due_date' => '2026-12-10',
        'description' => 'Internal description',
    ]);
    Payment::factory()->count(2)->for($deposit)->create([
        'amount' => '25.00',
        'bank_reference' => 'PRIVATE-BANK-REFERENCE',
        'notes' => 'Private payment note',
    ]);
    $fee = PaymentRequest::factory()->for($rental)->create([
        'type' => 'rental_fee',
        'amount' => '15.00',
        'due_date' => '2026-12-11',
    ]);
    Payment::factory()->for($fee)->create(['amount' => '5.00']);
    $user = $administrator ? User::factory()->admin()->create() : $rental->application->user;
    $routeName = 'api.v1.'.($administrator ? 'admin.' : '').'rental-applications.'.($detail ? 'show' : 'index');
    $path = $detail ? 'data' : 'data.0';

    $this->actingAs($user)
        ->getJson(route($routeName, $detail ? [$rental->application] : []))
        ->assertOk()
        ->assertJsonPath("{$path}.rental.id", $rental->id)
        ->assertJsonPath("{$path}.rental.status", 'reserved')
        ->assertJsonPath("{$path}.rental.starts_at", $rental->starts_at->toIso8601String())
        ->assertJsonPath("{$path}.rental.ends_at", $rental->ends_at->toIso8601String())
        ->assertJsonPath("{$path}.rental.bike.id", $rental->bike_id)
        ->assertJsonPath("{$path}.rental.bike.inventory_number", $rental->bike->inventory_number)
        ->assertJsonPath("{$path}.rental.bike.model", 'City Bike')
        ->assertJsonCount(2, "{$path}.rental.payment_requests")
        ->assertJsonPath("{$path}.rental.payment_requests.0.id", $deposit->id)
        ->assertJsonPath("{$path}.rental.payment_requests.0.type", 'deposit')
        ->assertJsonPath("{$path}.rental.payment_requests.0.amount", '50.00')
        ->assertJsonPath("{$path}.rental.payment_requests.0.paid_amount", '50.00')
        ->assertJsonPath("{$path}.rental.payment_requests.0.paid", true)
        ->assertJsonPath("{$path}.rental.payment_requests.0.currency", 'EUR')
        ->assertJsonPath("{$path}.rental.payment_requests.0.due_date", '2026-12-10')
        ->assertJsonPath("{$path}.rental.payment_requests.0.payment_reference", '0000000123')
        ->assertJsonPath("{$path}.rental.payment_requests.0.status", 'issued')
        ->assertJsonPath("{$path}.rental.payment_requests.1.id", $fee->id)
        ->assertJsonPath("{$path}.rental.payment_requests.1.paid_amount", '5.00')
        ->assertJsonPath("{$path}.rental.payment_requests.1.paid", false)
        ->assertJsonMissingPath("{$path}.rental.notes")
        ->assertJsonMissingPath("{$path}.rental.bike.serial_number")
        ->assertJsonMissingPath("{$path}.rental.bike.notes")
        ->assertJsonMissingPath("{$path}.rental.payment_requests.0.description")
        ->assertJsonMissingPath("{$path}.rental.payment_requests.0.payments")
        ->assertDontSee('PRIVATE-BANK-REFERENCE')
        ->assertDontSee('Private payment note');

    $this->assertDatabaseCount('rentals', 1);
    $this->assertDatabaseCount('payment_requests', 2);
    $this->assertDatabaseCount('payments', 3);
    $this->assertDatabaseHas('payment_requests', ['id' => $deposit->id, 'status' => 'issued']);
})->with([
    'customer list' => [false, false],
    'customer detail' => [false, true],
    'administrator list' => [true, false],
    'administrator detail' => [true, true],
]);

test('applications without a rental return null without inventing dates or payment instructions', function (bool $administrator, bool $detail): void {
    $application = RentalApplication::factory()->create();
    $user = $administrator ? User::factory()->admin()->create() : $application->user;
    $routeName = 'api.v1.'.($administrator ? 'admin.' : '').'rental-applications.'.($detail ? 'show' : 'index');

    $path = $detail ? 'data' : 'data.0';
    $originalAttributes = $application->fresh()->getAttributes();

    $response = $this->actingAs($user)
        ->getJson(route($routeName, $detail ? [$application] : []))
        ->assertOk()
        ->assertJsonPath("{$path}.start_date", null)
        ->assertJsonPath("{$path}.end_date", null)
        ->assertJsonPath("{$path}.bike_type", null)
        ->assertJsonPath("{$path}.rental", null);

    expect($response->json($path))->toHaveKeys(['start_date', 'end_date', 'bike_type'])
        ->and($application->fresh()->getAttributes())->toBe($originalAttributes);
})->with([
    'customer list' => [false, false],
    'customer detail' => [false, true],
    'administrator list' => [true, false],
    'administrator detail' => [true, true],
]);

test('a rental without payment requests or a bike model still has readable details', function (): void {
    $rental = Rental::factory()->for(Bike::factory()->state(['model' => null]))->create();

    $this->actingAs($rental->application->user)
        ->getJson(route('api.v1.rental-applications.show', $rental->application))
        ->assertOk()
        ->assertJsonPath('data.rental.bike.model', null)
        ->assertJsonPath('data.rental.payment_requests', []);
});

test('payment state uses the full received sum and treats cancelled requests separately', function (string $amount, array $payments, string $status, string $paidAmount, bool $paid): void {
    $paymentRequest = PaymentRequest::factory()->create(['amount' => $amount, 'status' => $status]);

    foreach ($payments as $receivedAmount) {
        Payment::factory()->for($paymentRequest)->create(['amount' => $receivedAmount]);
    }

    $application = $paymentRequest->rental->application;

    $this->actingAs($application->user)
        ->getJson(route('api.v1.rental-applications.show', $application))
        ->assertOk()
        ->assertJsonPath('data.rental.payment_requests.0.paid_amount', $paidAmount)
        ->assertJsonPath('data.rental.payment_requests.0.paid', $paid)
        ->assertJsonPath('data.rental.payment_requests.0.status', $status);
})->with([
    'no payment' => ['50.00', [], 'issued', '0.00', false],
    'partially paid' => ['50.00', ['25.00'], 'issued', '25.00', false],
    'one cent missing' => ['50.00', ['49.99'], 'issued', '49.99', false],
    'fully paid in parts' => ['50.00', ['25.00', '25.00'], 'issued', '50.00', true],
    'overpaid' => ['50.00', ['60.00'], 'issued', '60.00', true],
    'decimal sum' => ['0.30', ['0.10', '0.20'], 'issued', '0.30', true],
    'cancelled without payment' => ['50.00', [], 'cancelled', '0.00', false],
    'cancelled after payment' => ['50.00', ['50.00'], 'cancelled', '50.00', false],
]);

test('customers cannot see another customers rental or payment data through applications', function (): void {
    $ownedRental = Rental::factory()->create();
    $foreignRequest = PaymentRequest::factory()->create(['payment_reference' => '0000099999']);

    $this->actingAs($ownedRental->application->user)
        ->getJson(route('api.v1.rental-applications.index'))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.rental.id', $ownedRental->id)
        ->assertJsonPath('data.0.rental.payment_requests', [])
        ->assertDontSee('0000099999');

    $this->getJson(route('api.v1.rental-applications.show', $foreignRequest->rental->application))
        ->assertNotFound()
        ->assertDontSee('0000099999');
});
