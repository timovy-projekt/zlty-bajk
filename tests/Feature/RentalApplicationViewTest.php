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

test('the admin rejection button renders its csrf token and a processed click handler', function (): void {
    $admin = User::factory()->admin()->create();
    $response = $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk();
    $document = HTMLDocument::createFromString($response->getContent(), LIBXML_NOERROR);
    $template = $document->querySelector('template[x-for]');
    $card = HTMLDocument::createFromString('<meta charset="utf-8">'.$template->innerHTML, LIBXML_NOERROR);
    $button = collect($card->querySelectorAll('button'))->first(
        fn (Element $element): bool => trim($element->textContent) === 'Zamietnuť',
    );

    expect($button)->not->toBeNull()
        ->and($button->getAttribute('@click'))->not->toBeEmpty()
        ->and($button->getAttribute('@click'))->not->toContain('@js(')
        ->and($button->getAttribute('data-csrf-token'))->toBe(csrf_token());
});
