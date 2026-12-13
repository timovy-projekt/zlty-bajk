<?php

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

test('an administrator rejects a submitted application and records the actual reviewer and time', function (): void {
    $admin = User::factory()->admin()->create();
    $application = RentalApplication::factory()->create(['notes' => 'Original internal note']);
    $owner = $application->user_id;

    $this->actingAs($admin)
        ->patchJson(route('api.v1.admin.rental-applications.reject', $application), [
            'notes' => 'Nesplnené podmienky prenájmu.',
            'status' => 'approved',
            'reviewed_by' => $owner,
            'reviewed_at' => '2000-01-01',
            'user_id' => $admin->id,
        ])
        ->assertOk()
        ->assertJsonPath('data.status', 'rejected')
        ->assertJsonPath('data.reviewed_by', $admin->id)
        ->assertJsonPath('data.reviewed_at', now()->toIso8601String())
        ->assertJsonPath('data.user_id', $owner)
        ->assertJsonPath('data.notes', 'Nesplnené podmienky prenájmu.')
        ->assertJsonPath('data.actions.reject', null);

    $this->assertDatabaseHas('rental_applications', [
        'id' => $application->id,
        'user_id' => $owner,
        'status' => 'rejected',
        'reviewed_by' => $admin->id,
        'reviewed_at' => now()->toDateTimeString(),
    ]);
    $this->assertDatabaseCount('rentals', 0);
    $this->assertDatabaseCount('payment_requests', 0);
    $this->assertDatabaseCount('payments', 0);
});

test('rejecting without a new note preserves the existing internal note', function (): void {
    $application = RentalApplication::factory()->create(['notes' => 'Keep original note']);

    $this->actingAs(User::factory()->admin()->create())
        ->patchJson(route('api.v1.admin.rental-applications.reject', $application))
        ->assertOk()
        ->assertJsonPath('data.notes', 'Keep original note');
});

test('an explicit empty note can clear an old note during rejection', function (): void {
    $application = RentalApplication::factory()->create(['notes' => 'Old note']);

    $this->actingAs(User::factory()->admin()->create())
        ->patchJson(route('api.v1.admin.rental-applications.reject', $application), ['notes' => null])
        ->assertOk()
        ->assertJsonPath('data.notes', null);
});

test('a repeated decision cannot overwrite the first reviewer time or note', function (): void {
    $firstAdmin = User::factory()->admin()->create();
    $secondAdmin = User::factory()->admin()->create();
    $application = RentalApplication::factory()->create();

    $this->actingAs($firstAdmin)
        ->patchJson(route('api.v1.admin.rental-applications.reject', $application), ['notes' => 'First decision'])
        ->assertOk();
    $original = $application->fresh()->getAttributes();
    $this->travel(5)->minutes();

    $this->actingAs($secondAdmin)
        ->patchJson(route('api.v1.admin.rental-applications.reject', $application), ['notes' => 'Second decision'])
        ->assertConflict();

    expect($application->fresh()->getAttributes())->toBe($original);
});

test('applications outside submitted state cannot be rejected', function (string $status): void {
    $application = RentalApplication::factory()->create(['status' => $status]);
    $original = $application->fresh()->getAttributes();

    $this->actingAs(User::factory()->admin()->create())
        ->patchJson(route('api.v1.admin.rental-applications.reject', $application))
        ->assertConflict();

    expect($application->fresh()->getAttributes())->toBe($original);
})->with(['approved', 'rejected', 'cancelled']);

test('a submitted application with a linked rental cannot be rejected', function (): void {
    $application = RentalApplication::factory()->create();
    $rental = Rental::factory()->for($application, 'application')->create();
    $originalRental = $rental->fresh()->getAttributes();

    $this->actingAs(User::factory()->admin()->create())
        ->patchJson(route('api.v1.admin.rental-applications.reject', $application))
        ->assertConflict();

    expect($application->fresh()->status)->toBe('submitted')
        ->and($rental->fresh()->getAttributes())->toBe($originalRental);
});

test('inconsistent review metadata and future submissions are not overwritten', function (array $attributes): void {
    $application = RentalApplication::factory()->create($attributes);
    $original = $application->fresh()->getAttributes();

    $this->actingAs(User::factory()->admin()->create())
        ->patchJson(route('api.v1.admin.rental-applications.reject', $application))
        ->assertConflict();

    expect($application->fresh()->getAttributes())->toBe($original);
})->with([
    'already reviewed' => fn (): array => ['reviewed_at' => now()],
    'future submission' => fn (): array => ['submitted_at' => now()->addDay()],
]);

test('invalid rejection notes do not change the application', function (mixed $notes): void {
    $application = RentalApplication::factory()->create();

    $this->actingAs(User::factory()->admin()->create())
        ->patchJson(route('api.v1.admin.rental-applications.reject', $application), ['notes' => $notes])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('notes');

    expect($application->fresh()->status)->toBe('submitted')
        ->and($application->fresh()->reviewed_by)->toBeNull();
})->with(['array note' => [['invalid']], 'too long' => [str_repeat('a', 5001)]]);

test('only active verified administrators can reject applications', function (string $state): void {
    $application = RentalApplication::factory()->create();
    $admin = User::factory()->admin()->create();

    if ($state === 'customer') {
        $admin = $application->user;
    } elseif ($state === 'inactive') {
        $admin->is_active = false;
    } elseif ($state === 'unverified') {
        $admin->email_verified_at = null;
    } else {
        DB::table('user_roles')->insert(['id' => 3, 'code' => 'other', 'name' => 'Other']);
        $admin->role_id = 3;
    }

    $admin->save();

    $this->actingAs($admin)
        ->patchJson(route('api.v1.admin.rental-applications.reject', $application))
        ->assertForbidden();

    expect($application->fresh()->status)->toBe('submitted');
})->with(['customer', 'inactive', 'unverified', 'unknown role']);

test('review permissions are rechecked against the current administrator record', function (array $changes): void {
    $application = RentalApplication::factory()->create();
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    DB::table('users')->where('id', $admin->id)->update($changes);

    $this->patchJson(route('api.v1.admin.rental-applications.reject', $application))->assertForbidden();

    expect($application->fresh()->status)->toBe('submitted');
})->with([
    'deactivated administrator' => [['is_active' => false]],
    'changed administrator role' => [['role_id' => User::ROLE_CUSTOMER]],
]);

test('guests receive an authentication error when rejecting applications', function (): void {
    $application = RentalApplication::factory()->create();

    $this->patch(route('api.v1.admin.rental-applications.reject', $application))
        ->assertUnauthorized()
        ->assertHeader('Content-Type', 'application/json');
});

test('missing or nonnumeric application ids cannot be reviewed', function (string $id): void {
    $this->actingAs(User::factory()->admin()->create())
        ->patchJson(route('api.v1.admin.rental-applications.reject', $id))
        ->assertNotFound();
})->with(['99999', 'invalid']);

test('administrators get current customer and guardian review data from lists and details', function (bool $detail): void {
    $guardian = UserGuardian::factory()
        ->for(User::factory()->state(['date_of_birth' => '2010-12-01', 'id_number' => 'AB123456']))
        ->create(['id_number' => 'CD654321']);
    $application = RentalApplication::factory()->for($guardian->user)->create();
    $routeName = 'api.v1.admin.rental-applications.'.($detail ? 'show' : 'index');
    $path = $detail ? 'data' : 'data.0';

    $this->actingAs(User::factory()->admin()->create())
        ->getJson(route($routeName, $detail ? [$application] : []))
        ->assertOk()
        ->assertJsonPath("{$path}.review_details.date_of_birth", '2010-12-01')
        ->assertJsonPath("{$path}.review_details.id_number", 'AB123456')
        ->assertJsonPath("{$path}.review_details.is_active", true)
        ->assertJsonPath("{$path}.review_details.email_verified", true)
        ->assertJsonPath("{$path}.review_details.guardian.id_number", 'CD654321')
        ->assertJsonPath("{$path}.review_details.guardian.first_name", $guardian->first_name)
        ->assertJsonPath("{$path}.review_details.guardian.date_of_birth", $guardian->date_of_birth->toDateString())
        ->assertJsonPath("{$path}.actions.reject", route('api.v1.admin.rental-applications.reject', $application))
        ->assertJsonMissingPath("{$path}.review_details.password")
        ->assertJsonMissingPath("{$path}.review_details.remember_token")
        ->assertJsonMissingPath("{$path}.review_details.guardian.user_id");
})->with(['list' => false, 'detail' => true]);

test('missing optional review data remains null', function (): void {
    $application = RentalApplication::factory()->create();

    $this->actingAs(User::factory()->admin()->create())
        ->getJson(route('api.v1.admin.rental-applications.show', $application))
        ->assertOk()
        ->assertJsonPath('data.review_details.date_of_birth', null)
        ->assertJsonPath('data.review_details.id_number', null)
        ->assertJsonPath('data.review_details.guardian', null);
});

test('customer responses exclude private review data and administrator action urls', function (bool $detail): void {
    $guardian = UserGuardian::factory()->create(['id_number' => 'CD654321']);
    $application = RentalApplication::factory()->for($guardian->user)->create();

    $this->actingAs($guardian->user)
        ->getJson(route('api.v1.rental-applications.'.($detail ? 'show' : 'index'), $detail ? [$application] : []))
        ->assertOk()
        ->assertJsonMissingPath($detail ? 'data.review_details' : 'data.0.review_details')
        ->assertJsonMissingPath($detail ? 'data.actions.approve' : 'data.0.actions.approve')
        ->assertJsonMissingPath($detail ? 'data.actions.reject' : 'data.0.actions.reject')
        ->assertJsonPath($detail ? 'data.actions.cancel' : 'data.0.actions.cancel', route('api.v1.rental-applications.cancel', $application))
        ->assertDontSee('CD654321');
})->with(['list' => false, 'detail' => true]);

test('rejected applications no longer offer a rejection action', function (): void {
    $application = RentalApplication::factory()->create(['status' => 'rejected']);

    $this->actingAs(User::factory()->admin()->create())
        ->getJson(route('api.v1.admin.rental-applications.show', $application))
        ->assertOk()
        ->assertJsonPath('data.actions.reject', null);
});

test('a failed rejection save leaves status and review metadata unchanged', function (): void {
    $application = RentalApplication::factory()->create();
    $original = $application->fresh()->getAttributes();
    $this->actingAs(User::factory()->admin()->create())->withoutExceptionHandling();
    $event = 'eloquent.updating: '.RentalApplication::class;
    Event::listen($event, function (): never {
        throw new RuntimeException('Simulated review save failure');
    });

    try {
        expect(fn () => $this->patchJson(route('api.v1.admin.rental-applications.reject', $application)))
            ->toThrow(RuntimeException::class, 'Simulated review save failure');
    } finally {
        Event::forget($event);
    }

    expect($application->fresh()->getAttributes())->toBe($original);
});
