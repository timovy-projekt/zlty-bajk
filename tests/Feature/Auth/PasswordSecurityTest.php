<?php

use App\Models\User;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Tests\TestCase;

beforeEach(function (): void {
    Notification::fake();
});

function switchPasswordSecurityBrowser(TestCase $test, string $sessionId): void
{
    Auth::forgetGuards();
    session()->flush();
    session()->setId($sessionId);
    $test->withCookie(config('session.cookie'), $sessionId);
}

/** @return array<string, string> */
function passwordSecurityRegistrationData(string $email): array
{
    return [
        'first_name' => 'Security',
        'last_name' => 'Customer',
        'email' => $email,
        'street_address' => 'Test Street 1',
        'city' => 'Trnava',
        'postal_code' => '91701',
        'date_of_birth' => '1990-01-15',
        'password' => 'new-owner-password',
        'password_confirmation' => 'new-owner-password',
        'terms' => '1',
        'gdpr_consent' => '1',
    ];
}

test('changing an email invalidates reset tokens for the old and newly assigned addresses', function (): void {
    $previousOwner = User::factory()->create(['email' => 'reused@example.test']);
    $previousToken = Password::createToken($previousOwner);
    $previousOwner->update(['email' => 'previous-owner@example.test']);
    $user = User::factory()->create();
    $originalEmail = $user->email;
    Password::createToken($user);

    $this->actingAs($user)->patch(route('profile.update'), [
        'first_name' => $user->first_name,
        'last_name' => $user->last_name,
        'email' => 'reused@example.test',
    ])->assertSessionHasNoErrors()->assertRedirect(route('profile.edit'));

    $this->assertDatabaseMissing('password_reset_tokens', ['email' => $originalEmail]);
    $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'reused@example.test']);
    expect(Password::tokenExists($user->fresh(), $previousToken))->toBeFalse()
        ->and($user->fresh()->email_verified_at)->toBeNull()
        ->and(Hash::check('password', $user->fresh()->password))->toBeTrue();
});

test('a newly registered account cannot inherit an old reset token for a reused email', function (): void {
    $previousOwner = User::factory()->create(['email' => 'reused@example.test']);
    $previousToken = Password::createToken($previousOwner);
    $previousOwner->update(['email' => 'previous-owner@example.test']);

    $this->post(route('register'), passwordSecurityRegistrationData('reused@example.test'))
        ->assertSessionHasNoErrors();
    $newOwner = User::query()->where('email', 'reused@example.test')->sole();

    expect($newOwner->id)->not->toBe($previousOwner->id)
        ->and(Password::tokenExists($newOwner, $previousToken))->toBeFalse();
    $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'reused@example.test']);

    switchPasswordSecurityBrowser($this, Str::random(40));
    $this->post(route('password.store'), [
        'email' => $newOwner->email,
        'token' => $previousToken,
        'password' => 'old-owner-chosen-password',
        'password_confirmation' => 'old-owner-chosen-password',
    ])->assertSessionHasErrors('email');

    expect(Hash::check('new-owner-password', $newOwner->fresh()->password))->toBeTrue();
});

test('a token issued before an email change cannot reset a later account on that address', function (): void {
    $previousOwner = User::factory()->create(['email' => 'reused@example.test']);
    $previousToken = Password::createToken($previousOwner);
    $this->actingAs($previousOwner)->patch(route('profile.update'), [
        'first_name' => $previousOwner->first_name,
        'last_name' => $previousOwner->last_name,
        'email' => 'changed@example.test',
    ])->assertSessionHasNoErrors();

    switchPasswordSecurityBrowser($this, Str::random(40));
    $this->post(route('register'), passwordSecurityRegistrationData('reused@example.test'))
        ->assertSessionHasNoErrors();
    $newOwner = User::query()->where('email', 'reused@example.test')->sole();
    switchPasswordSecurityBrowser($this, Str::random(40));

    $this->post(route('password.store'), [
        'email' => $newOwner->email,
        'token' => $previousToken,
        'password' => 'old-owner-chosen-password',
        'password_confirmation' => 'old-owner-chosen-password',
    ])->assertSessionHasErrors('email');

    expect(Hash::check('new-owner-password', $newOwner->fresh()->password))->toBeTrue();
});

test('editing profile details without changing the email preserves a valid reset token', function (): void {
    $user = User::factory()->create();
    $token = Password::createToken($user);

    $this->actingAs($user)->patch(route('profile.update'), [
        'first_name' => 'Changed',
        'last_name' => $user->last_name,
        'email' => $user->email,
    ])->assertSessionHasNoErrors();

    expect(Password::tokenExists($user->fresh(), $token))->toBeTrue()
        ->and($user->fresh()->email_verified_at)->not->toBeNull();
});

test('a failed email update rolls back both the profile and reset token invalidation', function (): void {
    $previousOwner = User::factory()->create(['email' => 'reused@example.test']);
    $previousToken = Password::createToken($previousOwner);
    $previousOwner->update(['email' => 'previous-owner@example.test']);
    $user = User::factory()->create();
    $originalEmail = $user->email;
    $userToken = Password::createToken($user);
    $this->actingAs($user)->withoutExceptionHandling();
    $event = 'eloquent.updating: '.User::class;
    Event::listen($event, function (): never {
        throw new RuntimeException('Simulated profile save failure');
    });

    try {
        expect(fn () => $this->patch(route('profile.update'), [
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'email' => 'reused@example.test',
        ]))->toThrow(RuntimeException::class, 'Simulated profile save failure');
    } finally {
        Event::forget($event);
    }

    expect($user->fresh()->email)->toBe($originalEmail)
        ->and(Password::tokenExists($user->fresh(), $userToken))->toBeTrue();
    $previousOwner->email = 'reused@example.test';
    expect(Password::tokenExists($previousOwner, $previousToken))->toBeTrue();
});

test('password changes invalidate old browsers while the profile change browser stays authenticated', function (string $operation, string $channel): void {
    if ($channel === 'api') {
        $this->createRentalApplicationsTable();
        $this->createRentalDetailsTables();
    }

    $user = User::factory()->create();
    $this->post(route('login'), ['email' => $user->email, 'password' => 'password'])->assertSessionHasNoErrors();
    $firstBrowser = session()->getId();
    switchPasswordSecurityBrowser($this, $firstBrowser);
    $this->get(route('dashboard'))->assertOk();

    if ($channel === 'api') {
        $this->withCredentials()->getJson(route('api.v1.rental-applications.index'))->assertOk();
    }

    switchPasswordSecurityBrowser($this, Str::random(40));

    if ($operation === 'reset') {
        $this->post(route('password.store'), [
            'email' => $user->email,
            'token' => Password::createToken($user),
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertSessionHasNoErrors()->assertRedirect(route('login'));
    } else {
        $this->post(route('login'), ['email' => $user->email, 'password' => 'password'])->assertSessionHasNoErrors();
        $currentBrowser = session()->getId();
        $this->withCookie(config('session.cookie'), $currentBrowser)
            ->put(route('password.update'), [
                'current_password' => 'password',
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ])->assertSessionHasNoErrors();
        switchPasswordSecurityBrowser($this, $currentBrowser);
        $this->get(route('profile.edit'))->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    expect(Hash::check('new-password', $user->fresh()->password))->toBeTrue();
    switchPasswordSecurityBrowser($this, $firstBrowser);

    if ($channel === 'api') {
        $this->withCredentials()->getJson(route('api.v1.rental-applications.index'))->assertUnauthorized();
    } else {
        $this->get(route('dashboard'))->assertRedirect(route('login'));
    }

    $this->assertGuest();
})->with(['reset', 'profile'])->with(['web', 'api']);

test('a concurrent password change cannot be adopted by a stale session updating its profile', function (): void {
    $user = User::factory()->create();
    $this->post(route('login'), ['email' => $user->email, 'password' => 'password'])->assertSessionHasNoErrors();
    $browser = session()->getId();
    switchPasswordSecurityBrowser($this, $browser);
    $this->get(route('profile.edit'))->assertOk();
    Event::listen(TransactionBeginning::class, function () use ($user): void {
        DB::table('users')->where('id', $user->id)->update(['password' => Hash::make('concurrent-password')]);
    });

    try {
        $this->withCookie(config('session.cookie'), $browser)->patch(route('profile.update'), [
            'first_name' => 'Updated',
            'last_name' => $user->last_name,
            'email' => $user->email,
        ])->assertSessionHasNoErrors();
    } finally {
        Event::forget(TransactionBeginning::class);
    }

    expect(Hash::check('concurrent-password', $user->fresh()->password))->toBeTrue();
    switchPasswordSecurityBrowser($this, $browser);
    $this->get(route('dashboard'))->assertRedirect(route('login'));
});

test('password reset rejects malformed input without consuming the valid token', function (string $field, mixed $value): void {
    $user = User::factory()->create();
    $token = Password::createToken($user);
    $payload = [
        'email' => $user->email,
        'token' => $token,
        'password' => 'new-password',
        'password_confirmation' => 'new-password',
    ];
    $payload[$field] = $value;

    if ($field === 'password') {
        $payload['password_confirmation'] = $value;
    }

    $this->postJson(route('password.store'), $payload)
        ->assertUnprocessable()->assertJsonValidationErrors($field);

    expect(Password::tokenExists($user, $token))->toBeTrue()
        ->and(Hash::check('password', $user->fresh()->password))->toBeTrue();
})->with([
    'array token' => ['token', ['invalid']],
    'integer token' => ['token', 123],
    'array email' => ['email', ['invalid']],
    'array password' => ['password', ['invalid']],
]);
