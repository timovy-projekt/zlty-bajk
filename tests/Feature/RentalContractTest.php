<?php

use App\Models\Bike;
use App\Models\PaymentRequest;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\View\View;

beforeEach(function (): void {
    $this->createRentalApplicationsTable();
    $this->createRentalDetailsTables();
    $this->travelTo(now()->setDate(2026, 12, 1)->setTime(12, 0));
});

/** @return Closure(): string */
function rentalContractTextReader(): Closure
{
    $view = null;
    view()->composer('documents.rental-contract', function (View $renderedView) use (&$view): void {
        $view = $renderedView;
    });

    return function () use (&$view): string {
        return HTMLDocument::createFromString($view->render(), LIBXML_NOERROR)->body->textContent;
    };
}

test('the contract uses the selected rental owner bicycle dates and issued payment amounts', function (bool $administrator): void {
    $admin = User::factory()->admin()->create(['email' => 'reviewer@example.test']);
    $customer = User::factory()->create([
        'first_name' => 'Anna', 'last_name' => 'Nováková', 'email' => 'anna@example.test',
        'date_of_birth' => '1990-06-12', 'id_number' => 'AB123456',
        'street_address' => 'Testovacia 12', 'postal_code' => '917 01', 'city' => 'Trnava',
    ]);
    $application = RentalApplication::factory()->for($customer)->create(['status' => 'approved']);
    $rental = Rental::factory()->for($application, 'application')
        ->for(Bike::factory()->state(['inventory_number' => 'CLASSIC-001', 'model' => 'Classic City']))
        ->create(['starts_at' => '2026-12-01 10:00:00', 'ends_at' => '2027-12-01 10:00:00']);
    PaymentRequest::factory()->for($rental)->create(['type' => 'rental_fee', 'amount' => '20.10']);
    PaymentRequest::factory()->for($rental)->create(['type' => 'rental_fee', 'amount' => '9.90']);
    PaymentRequest::factory()->for($rental)->create(['type' => 'deposit', 'amount' => '50.00']);
    PaymentRequest::factory()->for($rental)->create(['type' => 'rental_fee', 'amount' => '999.99', 'status' => 'cancelled']);
    PaymentRequest::factory()->for($rental)->create(['type' => 'damage_fee', 'amount' => '77.77']);
    PaymentRequest::factory()->create(['amount' => '123.45']);
    Rental::factory()->for(RentalApplication::factory()->for($customer), 'application')->create();
    $before = $rental->fresh()->getAttributes();
    $readText = rentalContractTextReader();

    $response = $this->actingAs($administrator ? $admin : $customer)
        ->get(route('documents.rental.show', [$rental, 'user_id' => $admin->id]))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('Content-Disposition', 'inline; filename=najomna-zmluva-'.$rental->id.'.pdf');

    expect($response->getContent())->toStartWith('%PDF-')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and(Pdf::getDomPDF()->getCanvas()->get_page_count())->toBe(1);
    $text = $readText();
    expect($text)->toContain(
        'Anna Nováková', 'anna@example.test', 'Testovacia 12', 'AB123456',
        'CLASSIC-001', 'Classic City', '01.12.2026 10:00', '01.12.2027 10:00',
        '30,00 €', '50,00 €', str_pad((string) $rental->id, 6, '0', STR_PAD_LEFT),
    )->not->toContain('reviewer@example.test', '999,99', '77,77', '123,45', '[suma]', '[číslo]', '[typ a označenie bicykla]');
    expect($rental->fresh()->getAttributes())->toBe($before);

    if (getenv('BAJKUJ_PDF_PREVIEW') === '1' && ! $administrator) {
        File::ensureDirectoryExists(base_path('.local/pdf-previews'));
        File::put(base_path('.local/pdf-previews/rental-contract-preview.pdf'), $response->getContent());
    }
})->with(['owner' => false, 'administrator' => true]);

test('missing payment requests and optional bicycle details are stated without invented values', function (): void {
    $rental = Rental::factory()->for(Bike::factory()->state(['model' => null]))->create();
    PaymentRequest::factory()->for($rental)->create(['type' => 'deposit', 'status' => 'cancelled', 'amount' => '50.00']);
    $readText = rentalContractTextReader();

    $this->actingAs($rental->user)->get(route('documents.rental.show', $rental))
        ->assertOk()->assertHeader('Content-Type', 'application/pdf');

    $text = $readText();
    expect($text)->toContain('Model neuvedený')
        ->and(substr_count($text, 'Neuvedené (chýba platobný predpis)'))->toBe(2)
        ->and($text)->not->toContain('0,00 €', '50,00 €');
});

test('historical rental status is shown in its contract', function (): void {
    $rental = Rental::factory()->create(['status' => 'cancelled']);
    $readText = rentalContractTextReader();

    $this->actingAs($rental->user)->get(route('documents.rental.show', $rental))->assertOk();

    expect($readText())->toContain('Stav prenájmu: Zrušený');
});

test('a customer cannot read another customers rental contract', function (): void {
    $rental = Rental::factory()->create();
    Pdf::shouldReceive('loadView')->never();

    $this->actingAs(User::factory()->create())
        ->get(route('documents.rental.show', $rental))
        ->assertNotFound()
        ->assertDontSee($rental->user->email);
});

test('guests must sign in before reading a specific rental contract', function (): void {
    $rental = Rental::factory()->create();
    Pdf::shouldReceive('loadView')->never();

    $this->get(route('documents.rental.show', $rental))->assertRedirect(route('login'));
});

test('unverified accounts must verify before reading a specific rental contract', function (): void {
    $rental = Rental::factory()->create();
    $user = $rental->user;
    $user->email_verified_at = null;
    $user->save();
    Pdf::shouldReceive('loadView')->never();

    $this->actingAs($user)->get(route('documents.rental.show', $rental))->assertRedirect(route('verification.notice'));
});

test('inactive accounts cannot use an old session to read a rental contract', function (): void {
    $rental = Rental::factory()->create();
    $user = $rental->user;
    $user->is_active = false;
    $user->save();
    Pdf::shouldReceive('loadView')->never();

    $this->actingAs($user)->get(route('documents.rental.show', $rental))->assertRedirect(route('login'));
    $this->assertGuest();
});

test('unrecognized roles cannot read rental contracts even when they own the rental', function (): void {
    $rental = Rental::factory()->create();
    DB::table('user_roles')->insert(['id' => 3, 'code' => 'other', 'name' => 'Other']);
    $user = $rental->user;
    $user->role_id = 3;
    $user->save();
    Pdf::shouldReceive('loadView')->never();

    $this->actingAs($user)->get(route('documents.rental.show', $rental))->assertForbidden();
});

test('missing or nonnumeric rental ids do not generate contracts', function (string $id): void {
    Pdf::shouldReceive('loadView')->never();

    $this->actingAs(User::factory()->admin()->create())
        ->get(route('documents.rental.show', $id))->assertNotFound();
})->with(['99999', 'invalid']);

test('the generic contract link opens a selection instead of choosing an arbitrary rental', function (bool $administrator): void {
    $user = $administrator ? User::factory()->admin()->create() : User::factory()->create();
    Pdf::shouldReceive('loadView')->never();

    $this->actingAs($user)->get(route('documents.rental'))
        ->assertRedirect($administrator ? route('admin.dashboard') : route('dashboard', ['tab' => 'applications']))
        ->assertSessionHas('document-status');
})->with(['customer' => false, 'administrator' => true]);

test('application APIs expose the contract link for the selected rental', function (bool $administrator, bool $detail): void {
    $rental = Rental::factory()->create();
    $user = $administrator ? User::factory()->admin()->create() : $rental->user;
    $routeName = 'api.v1.'.($administrator ? 'admin.' : '').'rental-applications.'.($detail ? 'show' : 'index');

    $this->actingAs($user)
        ->getJson(route($routeName, $detail ? [$rental->application] : []))
        ->assertOk()
        ->assertJsonPath(($detail ? 'data' : 'data.0').'.rental.contract_url', route('documents.rental.show', $rental));
})->with([
    'customer list' => [false, false], 'customer detail' => [false, true],
    'admin list' => [true, false], 'admin detail' => [true, true],
]);

test('the provided customer and administrator views bind contract links to the rental', function (bool $administrator): void {
    $user = $administrator ? User::factory()->admin()->create() : User::factory()->create();
    $response = $this->actingAs($user)->get($administrator ? route('admin.dashboard') : route('dashboard', ['tab' => 'applications']))->assertOk();
    $document = HTMLDocument::createFromString($response->getContent(), LIBXML_NOERROR);
    $template = $document->querySelector('template[x-for]');
    $card = HTMLDocument::createFromString('<meta charset="utf-8">'.$template->innerHTML, LIBXML_NOERROR);
    $link = collect($card->querySelectorAll('a'))->first(
        fn (Element $element): bool => trim($element->textContent) === 'Nájomná zmluva (PDF)',
    );

    expect($link)->not->toBeNull()
        ->and($link->getAttribute(':href'))->toBe('application.rental?.contract_url')
        ->and($link->getAttribute('target'))->toBe('_blank')
        ->and($link->getAttribute('rel'))->toContain('noopener');
})->with(['customer' => false, 'administrator' => true]);

test('unsupported payment currencies are not presented as euro amounts', function (): void {
    $request = PaymentRequest::factory()->create(['currency' => 'USD']);
    Pdf::shouldReceive('loadView')->never();

    $this->actingAs($request->rental->user)->get(route('documents.rental.show', $request->rental))->assertConflict();
});
