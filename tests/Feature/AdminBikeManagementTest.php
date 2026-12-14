<?php

use App\Models\Bike;
use App\Models\Rental;
use App\Models\User;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->createBikeTypesTable();
    $this->createRentalApplicationsTable();
    $this->createRentalDetailsTables();
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function adminBikeData(array $overrides = []): array
{
    return array_replace([
        'inventory_number' => 'NEW-001',
        'serial_number' => 'SERIAL-001',
        'model' => 'City Bike',
        'bike_type' => 'junior',
        'status' => 'ready',
        'notes' => 'Testovací bicykel',
    ], $overrides);
}

test('an administrator creates a categorized bicycle using only validated fields', function (): void {
    $this->actingAs(User::factory()->admin()->create())
        ->post(route('admin.bikes.store'), adminBikeData([
            'id' => 99999,
            'created_at' => '2000-01-01',
            'updated_at' => '2000-01-01',
        ]))
        ->assertRedirect(route('admin.bikes.index'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status', 'Bicykel bol pridaný.');

    $bike = Bike::query()->sole();
    expect($bike->id)->not->toBe(99999)
        ->and($bike->created_at->year)->toBe(now()->year);
    $this->assertDatabaseHas('bikes', adminBikeData());
});

test('bicycles may omit optional details and share a null serial number', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    foreach (['OPTIONAL-1', 'OPTIONAL-2'] as $inventoryNumber) {
        $this->post(route('admin.bikes.store'), [
            'inventory_number' => $inventoryNumber,
            'bike_type' => 'standard',
            'status' => 'ready',
        ])->assertRedirect(route('admin.bikes.index'))->assertSessionHasNoErrors();
    }

    expect(Bike::query()->whereNull('serial_number')->whereNull('model')->whereNull('notes')->count())->toBe(2);
});

test('invalid bicycle fields cannot create records', function (string $field, mixed $value): void {
    $this->actingAs(User::factory()->admin()->create())
        ->postJson(route('admin.bikes.store'), adminBikeData([$field => $value]))
        ->assertUnprocessable()->assertJsonValidationErrors($field);

    $this->assertDatabaseCount('bikes', 0);
})->with([
    'missing inventory' => ['inventory_number', null],
    'long inventory' => ['inventory_number', str_repeat('a', 51)],
    'long serial number' => ['serial_number', str_repeat('a', 101)],
    'long model' => ['model', str_repeat('a', 151)],
    'unknown category' => ['bike_type', 'unknown'],
    'missing category' => ['bike_type', null],
    'unknown status' => ['status', 'available'],
    'invalid notes' => ['notes', ['invalid']],
    'long notes' => ['notes', str_repeat('a', 5001)],
]);

test('duplicate inventory and serial numbers are rejected', function (string $field): void {
    $bike = Bike::factory()->create(['serial_number' => 'EXISTING-SERIAL']);

    $this->actingAs(User::factory()->admin()->create())
        ->postJson(route('admin.bikes.store'), adminBikeData([$field => $bike->{$field}]))
        ->assertUnprocessable()->assertJsonValidationErrors($field);

    $this->assertDatabaseCount('bikes', 1);
})->with(['inventory_number', 'serial_number']);

test('an administrator updates editable fields while identifiers and creation time remain unchanged', function (): void {
    $bike = Bike::factory()->create(['serial_number' => 'IMMUTABLE-SERIAL']);
    $originalCreatedAt = $bike->created_at;

    $this->actingAs(User::factory()->admin()->create())
        ->patch(route('admin.bikes.update', $bike), adminBikeData([
            'id' => 99999,
            'inventory_number' => $bike->inventory_number,
            'serial_number' => 'FORGED-SERIAL',
            'created_at' => '2000-01-01',
            'updated_at' => '2000-01-01',
            'bike_type' => 'senior',
            'status' => 'maintenance',
            'model' => null,
            'notes' => null,
        ]))
        ->assertRedirect(route('admin.bikes.index'))->assertSessionHasNoErrors();

    expect($bike->fresh()->serial_number)->toBe('IMMUTABLE-SERIAL')
        ->and($bike->fresh()->created_at->equalTo($originalCreatedAt))->toBeTrue()
        ->and($bike->fresh()->bike_type)->toBe('senior')
        ->and($bike->fresh()->status)->toBe('maintenance')
        ->and($bike->fresh()->model)->toBeNull()
        ->and($bike->fresh()->notes)->toBeNull();
    $this->assertDatabaseCount('bikes', 1);
});

test('an update cannot take another bicycle inventory number', function (): void {
    $bike = Bike::factory()->create();
    $other = Bike::factory()->create();
    $original = $bike->fresh()->getAttributes();

    $this->actingAs(User::factory()->admin()->create())
        ->patchJson(route('admin.bikes.update', $bike), adminBikeData(['inventory_number' => $other->inventory_number]))
        ->assertUnprocessable()->assertJsonValidationErrors('inventory_number');

    expect($bike->fresh()->getAttributes())->toBe($original);
});

test('an administrator deletes a bicycle without rental history', function (): void {
    $bike = Bike::factory()->create();

    $this->actingAs(User::factory()->admin()->create())
        ->delete(route('admin.bikes.destroy', $bike))
        ->assertRedirect(route('admin.bikes.index'))->assertSessionHasNoErrors();

    $this->assertDatabaseMissing('bikes', ['id' => $bike->id]);
});

test('a bicycle referenced by any rental cannot be deleted', function (string $status): void {
    $bike = Bike::factory()->create();
    $rental = Rental::factory()->for($bike)->create(['status' => $status]);

    $this->actingAs(User::factory()->admin()->create())
        ->delete(route('admin.bikes.destroy', $bike))
        ->assertRedirect(route('admin.bikes.index'))
        ->assertSessionHasErrors('bike')
        ->assertSessionHas('status', fn (string $message): bool => str_contains($message, 'nemožno ho odstrániť'));

    expect($bike->fresh())->not->toBeNull()
        ->and($rental->fresh())->not->toBeNull();
})->with(['reserved', 'active', 'overdue', 'closed', 'cancelled']);

test('only active verified administrators can mutate bicycles', function (string $account, string $action): void {
    $bike = Bike::factory()->create();
    $original = $bike->fresh()->getAttributes();

    if ($account !== 'guest') {
        $user = $account === 'customer' ? User::factory()->create() : User::factory()->admin()->create([
            'is_active' => $account !== 'inactive',
            'email_verified_at' => $account === 'unverified' ? null : now(),
        ]);
        $this->actingAs($user);
    }

    $response = match ($action) {
        'store' => $this->postJson(route('admin.bikes.store'), adminBikeData()),
        'update' => $this->patchJson(route('admin.bikes.update', $bike), adminBikeData()),
        'destroy' => $this->deleteJson(route('admin.bikes.destroy', $bike)),
    };
    $response->assertStatus($account === 'guest' ? 401 : 403);

    expect($bike->fresh()->getAttributes())->toBe($original);
    $this->assertDatabaseCount('bikes', 1);
})->with(['guest', 'customer', 'inactive', 'unverified'])->with(['store', 'update', 'destroy']);

test('bicycle mutations recheck the current administrator account', function (array $changes, string $action): void {
    $admin = User::factory()->admin()->create();
    $bike = Bike::factory()->create();
    $original = $bike->fresh()->getAttributes();
    $this->actingAs($admin);
    DB::table('users')->where('id', $admin->id)->update($changes);

    $response = match ($action) {
        'store' => $this->postJson(route('admin.bikes.store'), adminBikeData()),
        'update' => $this->patchJson(route('admin.bikes.update', $bike), adminBikeData()),
        'destroy' => $this->deleteJson(route('admin.bikes.destroy', $bike)),
    };
    $response->assertForbidden();

    expect($bike->fresh()->getAttributes())->toBe($original);
    $this->assertDatabaseCount('bikes', 1);
})->with([
    'inactive' => [['is_active' => false]],
    'customer role' => [['role_id' => User::ROLE_CUSTOMER]],
    'unverified email' => [['email_verified_at' => null]],
])->with(['store', 'update', 'destroy']);

test('bicycle updates and deletes return not found for missing or nonnumeric ids', function (string $id): void {
    $this->actingAs(User::factory()->admin()->create());
    $this->patchJson(route('admin.bikes.update', $id), adminBikeData())->assertNotFound();
    $this->deleteJson(route('admin.bikes.destroy', $id))->assertNotFound();
})->with(['99999', 'invalid']);

test('a bicycle with rental history can be retired without losing the rental', function (): void {
    $bike = Bike::factory()->create(['bike_type' => 'junior']);
    $rental = Rental::factory()->for($bike)->create();

    $this->actingAs(User::factory()->admin()->create())
        ->patch(route('admin.bikes.update', $bike), adminBikeData(['status' => 'retired']))
        ->assertRedirect(route('admin.bikes.index'))->assertSessionHasNoErrors();

    expect($bike->fresh()->status)->toBe('retired')
        ->and($rental->fresh()->bike_id)->toBe($bike->id);
});

test('a bicycle category cannot change while it has an open reservation or rental', function (string $status): void {
    $bike = Bike::factory()->create(['bike_type' => 'junior']);
    Rental::factory()->for($bike)->create([
        'status' => 'closed',
        'starts_at' => now()->subDays(3),
        'ends_at' => now()->subDay(),
        'handed_over_at' => now()->subDays(3),
        'returned_at' => now()->subDay(),
    ]);
    $rental = Rental::factory()->for($bike)->create([
        'status' => $status,
        'handed_over_at' => $status === 'reserved' ? null : now(),
    ]);
    $originalBike = $bike->fresh()->getAttributes();
    $originalRental = $rental->fresh()->getAttributes();

    $this->actingAs(User::factory()->admin()->create())
        ->patchJson(route('admin.bikes.update', $bike), adminBikeData([
            'inventory_number' => 'CHANGED-INVENTORY',
            'bike_type' => 'senior',
            'status' => 'maintenance',
        ]))->assertUnprocessable()->assertJsonValidationErrors('bike_type');

    expect($bike->fresh()->getAttributes())->toBe($originalBike)
        ->and($rental->fresh()->getAttributes())->toBe($originalRental);
    $this->assertDatabaseCount('rentals', 2);
})->with(['reserved', 'active', 'overdue']);

test('a bicycle category may change after all its rentals have ended', function (string $status): void {
    $bike = Bike::factory()->create(['bike_type' => 'junior']);
    Rental::factory()->for($bike)->create([
        'status' => $status,
        'handed_over_at' => $status === 'closed' ? now()->subDay() : null,
        'returned_at' => $status === 'closed' ? now() : null,
    ]);

    $this->actingAs(User::factory()->admin()->create())
        ->patch(route('admin.bikes.update', $bike), adminBikeData(['bike_type' => 'senior']))
        ->assertSessionHasNoErrors()->assertRedirect(route('admin.bikes.index'));

    expect($bike->fresh()->bike_type)->toBe('senior');
    $this->assertDatabaseCount('rentals', 1);
})->with(['closed', 'cancelled']);

test('an open reservation does not prevent editing bicycle details without changing its category', function (): void {
    $bike = Bike::factory()->create(['bike_type' => 'junior']);
    $rental = Rental::factory()->for($bike)->create();

    $this->actingAs(User::factory()->admin()->create())
        ->patch(route('admin.bikes.update', $bike), adminBikeData([
            'inventory_number' => 'CORRECTED-INVENTORY',
            'bike_type' => 'junior',
            'model' => 'Corrected model',
        ]))->assertSessionHasNoErrors()->assertRedirect(route('admin.bikes.index'));

    expect($bike->fresh()->inventory_number)->toBe('CORRECTED-INVENTORY')
        ->and($bike->fresh()->model)->toBe('Corrected model')
        ->and($rental->fresh()->bike_id)->toBe($bike->id);
});

test('bicycle list filters reject invalid types and unsupported values', function (string $field, mixed $value): void {
    $this->actingAs(User::factory()->admin()->create())
        ->getJson(route('admin.bikes.index', [$field => $value]))
        ->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'array search' => ['q', ['invalid']],
    'array status' => ['status', ['invalid']],
    'array page size' => ['per_page', ['invalid']],
    'array page' => ['page', ['invalid']],
    'long search' => ['q', str_repeat('a', 256)],
    'unknown status' => ['status', 'invalid'],
    'unsupported page size' => ['per_page', 500],
    'negative page' => ['page', -1],
]);
