<?php

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    $this->createBikeTypesTable();
    if (! Schema::hasTable('bikes')) {
        Schema::create('bikes', function (Blueprint $table): void {
            $table->id();
            $table->string('inventory_number', 50)->unique();
            $table->string('serial_number', 100)->nullable()->unique();
            $table->string('model', 150)->nullable();
            $table->string('bike_type', 30)->nullable();
            $table->string('status', 20)->default('ready');
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }
});

function insertAdminTestBike(array $overrides = []): int
{
    return DB::table('bikes')->insertGetId(array_merge([
        'inventory_number' => 'B-001',
        'serial_number' => 'SN-CB-0001',
        'model' => 'City Cruiser',
        'status' => 'ready',
        'notes' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides));
}

test('guests are redirected away from the bicycle administration', function (): void {
    $this->get(route('admin.bikes.index'))->assertRedirect(route('login'));
});

test('customers cannot open the bicycle administration', function (): void {
    $customer = User::factory()->create();

    $this->actingAs($customer)
        ->get(route('admin.bikes.index'))
        ->assertForbidden();
});

test('administrators can see bicycles and their status', function (): void {
    $admin = User::factory()->admin()->create();

    insertAdminTestBike();
    insertAdminTestBike([
        'inventory_number' => 'B-002',
        'serial_number' => 'SN-CB-0002',
        'model' => 'Mountain Pro',
        'status' => 'maintenance',
    ]);

    $this->actingAs($admin)
        ->get(route('admin.bikes.index'))
        ->assertOk()
        ->assertSee('B-001')
        ->assertSee('B-002')
        ->assertSee('City Cruiser')
        ->assertSee('Mountain Pro')
        ->assertSee('Pripravený')
        ->assertSee('V servise');
});

test('administrators can search bicycles by id, model and status', function (): void {
    $admin = User::factory()->admin()->create();

    $firstBikeId = insertAdminTestBike([
        'inventory_number' => 'ALPHA',
        'serial_number' => 'SN-ALPHA',
        'model' => 'Road Runner',
    ]);

    insertAdminTestBike([
        'inventory_number' => 'BETA',
        'serial_number' => 'SN-BETA',
        'model' => 'Trail Rider',
        'status' => 'maintenance',
    ]);

    $this->actingAs($admin)
        ->get(route('admin.bikes.index', ['q' => (string) $firstBikeId]))
        ->assertOk()
        ->assertSee('ALPHA')
        ->assertDontSee('BETA');

    $this->get(route('admin.bikes.index', ['q' => 'Trail']))
        ->assertOk()
        ->assertSee('BETA')
        ->assertDontSee('ALPHA');

    $this->get(route('admin.bikes.index', ['status' => 'maintenance']))
        ->assertOk()
        ->assertSee('BETA')
        ->assertDontSee('ALPHA');
});

test('administrators can choose a page size', function (): void {
    $admin = User::factory()->admin()->create();

    foreach (range(1, 12) as $number) {
        insertAdminTestBike([
            'inventory_number' => 'B-'.str_pad((string) $number, 3, '0', STR_PAD_LEFT),
            'serial_number' => 'SN-'.$number,
        ]);
    }

    $this->actingAs($admin)
        ->get(route('admin.bikes.index', ['per_page' => 20]))
        ->assertOk()
        ->assertViewHas('bikes', fn ($bikes): bool => $bikes->perPage() === 20 && $bikes->total() === 12);
});

test('bicycle forms use the available backend actions and expose only editable fields', function (): void {
    $admin = User::factory()->admin()->create();
    $bikeId = insertAdminTestBike();

    $response = $this->actingAs($admin)->get(route('admin.bikes.index'))
        ->assertOk()
        ->assertDontSee('príslušné serverové akcie');

    $document = new DOMDocument;
    $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($document);

    foreach ([
        'create-bike-title' => route('admin.bikes.store'),
        "edit-bike-{$bikeId}-title" => route('admin.bikes.update', $bikeId),
        "delete-bike-{$bikeId}-title" => route('admin.bikes.destroy', $bikeId),
    ] as $title => $action) {
        expect($xpath->query("//form[@aria-labelledby='{$title}' and @action='{$action}']")->length)->toBe(1)
            ->and($xpath->query("//form[@aria-labelledby='{$title}']//button[@type='submit' and not(@disabled)]")->length)->toBe(1);
    }

    $edit = "//form[@aria-labelledby='edit-bike-{$bikeId}-title']";
    foreach (['inventory_number', 'model', 'status', 'notes'] as $name) {
        expect($xpath->query("{$edit}//*[@name='{$name}']")->length)->toBe(1);
    }
    foreach (['id', 'serial_number', 'created_at', 'updated_at'] as $name) {
        expect($xpath->query("{$edit}//*[@name='{$name}']")->length)->toBe(0);
    }
    expect($xpath->query("//form[@aria-labelledby='create-bike-title']//*[@name='serial_number']")->length)->toBe(1)
        ->and($xpath->query("{$edit}//select[@name='status']/option")->length)->toBe(4);
});

test('bicycle forms use configured actions and restore only the submitted edit form', function (): void {
    $admin = User::factory()->admin()->create();
    $bikeId = insertAdminTestBike();
    $otherBikeId = insertAdminTestBike(['inventory_number' => 'B-002', 'serial_number' => 'SN-002']);
    $this->actingAs($admin)->get(route('admin.bikes.index'))->assertOk();

    $invalidInventoryNumber = 'UPRAVENE'.str_repeat('X', 50);

    $this->withCookie(config('session.cookie'), session()->getId())
        ->from(route('admin.bikes.index'))
        ->patch(route('admin.bikes.update', $bikeId), [
            '_bike_form' => "edit-bike-{$bikeId}",
            'inventory_number' => $invalidInventoryNumber,
            'bike_type' => 'junior',
            'status' => 'lost',
            'notes' => 'Nová poznámka',
        ])->assertRedirect(route('admin.bikes.index'))->assertSessionHasErrors('inventory_number');
    $response = $this->withCookie(config('session.cookie'), session()->getId())
        ->get(route('admin.bikes.index'))->assertOk();

    $document = new DOMDocument;
    $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($document);
    $edit = "//form[@aria-labelledby='edit-bike-{$bikeId}-title']";
    $otherEdit = "//form[@aria-labelledby='edit-bike-{$otherBikeId}-title']";

    expect($xpath->query("//form[@aria-labelledby='create-bike-title' and @action='".route('admin.bikes.store')."']//button[@type='submit' and not(@disabled)]")->length)->toBe(1)
        ->and($xpath->query("{$edit}[@action='".route('admin.bikes.update', $bikeId)."']//input[@name='_method' and @value='PATCH']")->length)->toBe(1)
        ->and($xpath->query("//form[@aria-labelledby='delete-bike-{$bikeId}-title' and @action='".route('admin.bikes.destroy', $bikeId)."']//input[@name='_method' and @value='DELETE']")->length)->toBe(1)
        ->and($xpath->query("{$edit}//input[@name='inventory_number' and @value='{$invalidInventoryNumber}']")->length)->toBe(1)
        ->and($xpath->query("{$edit}//option[@value='lost' and @selected]")->length)->toBe(1)
        ->and($xpath->query("{$edit}//textarea[@name='notes']")->item(0)->textContent)->toBe('Nová poznámka')
        ->and($xpath->query("{$otherEdit}//input[@name='inventory_number' and @value='B-002']")->length)->toBe(1)
        ->and($xpath->query("{$otherEdit}//*[@aria-invalid='true']")->length)->toBe(0);
});
