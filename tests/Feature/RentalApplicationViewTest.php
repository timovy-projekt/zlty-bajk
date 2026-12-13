<?php

use App\Models\User;
use Dom\Element;
use Dom\HTMLDocument;

test('guests are redirected away from the rental application administration', function (): void {
    $this->get(route('admin.rental-applications.index'))->assertRedirect(route('login'));
});

test('customers cannot open the rental application administration', function (): void {
    $customer = User::factory()->create();

    $this->actingAs($customer)
        ->get(route('admin.rental-applications.index'))
        ->assertForbidden();
});

test('administrators see the rental application list wired to the admin api', function (): void {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)
        ->get(route('admin.rental-applications.index'))
        ->assertOk()
        ->assertSee('Žiadosti o prenájom')
        ->assertSee(route('api.v1.admin.rental-applications.index'), false);
});

test('customers see their applications tab wired to the customer api', function (): void {
    $customer = User::factory()->create();

    $this->actingAs($customer)
        ->get(route('dashboard', ['tab' => 'applications']))
        ->assertOk()
        ->assertSee('Moje žiadosti')
        ->assertSee(route('api.v1.rental-applications.index'), false)
        ->assertDontSee(route('api.v1.admin.rental-applications.index'), false);
});

test('application views render requested term and bike type bindings separately from the rental term', function (string $routeName): void {
    $user = $routeName === 'dashboard' ? User::factory()->create() : User::factory()->admin()->create();
    $response = $this->actingAs($user)
        ->get(route($routeName, $routeName === 'dashboard' ? ['tab' => 'applications'] : []))
        ->assertOk()
        ->assertSee('Požadovaný termín')
        ->assertSee('Požadovaný typ bicykla');
    $document = HTMLDocument::createFromString($response->getContent(), LIBXML_NOERROR);
    $template = $document->querySelector('template[x-for]');
    $card = HTMLDocument::createFromString('<meta charset="utf-8">'.$template->innerHTML, LIBXML_NOERROR);

    expect($card->querySelector('dd[x-text="requestedTermLabel(application)"]'))->not->toBeNull()
        ->and($card->querySelector('dd[x-text="requestedBikeTypeLabel(application)"]'))->not->toBeNull()
        ->and($card->querySelector('dd[x-text="termLabel(application)"]'))->not->toBeNull();
})->with(['dashboard', 'admin.dashboard', 'admin.rental-applications.index']);

test('admin decision buttons render their csrf token and processed click handlers', function (string $label, string $method): void {
    $admin = User::factory()->admin()->create();
    $response = $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk();
    $document = HTMLDocument::createFromString($response->getContent(), LIBXML_NOERROR);
    $template = $document->querySelector('template[x-for]');
    $card = HTMLDocument::createFromString('<meta charset="utf-8">'.$template->innerHTML, LIBXML_NOERROR);
    $button = collect($card->querySelectorAll('button'))->first(
        fn (Element $element): bool => trim($element->textContent) === $label,
    );

    expect($button)->not->toBeNull()
        ->and($button->getAttribute('@click'))->not->toBeEmpty()
        ->and($button->getAttribute('@click'))->not->toContain('@js(')
        ->and($button->getAttribute('@click'))->toBe($method.'(application, $el.dataset.csrfToken)')
        ->and($button->hasAttribute('disabled'))->toBeFalse()
        ->and($button->getAttribute(':disabled'))->toContain('application.actions?.'.$method)
        ->and($button->getAttribute('x-show'))->toBe("application.status === 'submitted'")
        ->and($button->getAttribute('data-csrf-token'))->toBe(csrf_token());
})->with([
    'reject' => ['Zamietnuť', 'reject'],
    'approve' => ['Schváliť', 'approve'],
]);
