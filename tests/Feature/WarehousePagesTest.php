<?php

use App\Enums\DocumentStatus;
use App\Models\Party;
use App\Models\Sale;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('warehouses index route exists and requires auth', function () {
    expect(route('warehouses.index'))->toBe(url('/warehouses'));

    $this->get(route('warehouses.index'))->assertRedirect();
});

test('warehouses index lists warehouses with code, name, address, status, and sales count', function () {
    $user = User::factory()->create();
    $warehouse = Warehouse::factory()->create([
        'code' => 'WH-100',
        'name' => 'Main Store',
        'address' => '12 Main Street',
    ]);
    Sale::factory()->for($warehouse)->create();

    $component = Livewire::actingAs($user)->test('livewire.warehouses.index')
        ->assertSee('WH-100')
        ->assertSee('Main Store')
        ->assertSee('12 Main Street')
        ->assertSee(__('warehouses.active'));

    expect($component->instance()->warehouses()->first()->sales_count)->toBe(1);
});

test('warehouses search matches the given field', function (string $value) {
    $user = User::factory()->create();
    Warehouse::factory()->create(['name' => 'Annex', 'code' => 'WH-111']);
    Warehouse::factory()->create(['name' => 'Depot', 'code' => 'WH-222']);

    Livewire::actingAs($user)->test('livewire.warehouses.index')
        ->set('search', $value)
        ->assertSee($value)
        ->assertDontSee($value === 'Annex' ? 'Depot' : 'Annex');
})->with([
    'name' => ['Annex'],
    'code' => ['WH-222'],
]);

test('warehouses search with no match shows the empty state', function () {
    $user = User::factory()->create();
    Warehouse::factory()->create(['name' => 'Annex']);

    Livewire::actingAs($user)->test('livewire.warehouses.index')
        ->set('search', 'zzzz')
        ->assertSee(__('warehouses.no_records'));
});

test('warehouses index paginates at ten records', function () {
    $user = User::factory()->create();

    foreach (range(1, 11) as $number) {
        Warehouse::factory()->create(['name' => sprintf('Warehouse %02d', $number)]);
    }

    Livewire::actingAs($user)->test('livewire.warehouses.index')
        ->assertSee('Warehouse 11')
        ->assertDontSee('Warehouse 01');
});

test('warehouses index refreshes when warehouse events fire', function () {
    $user = User::factory()->create();
    $warehouse = Warehouse::factory()->create(['name' => 'Before Update']);

    $component = Livewire::actingAs($user)->test('livewire.warehouses.index');

    expect($component->html())->toContain('Before Update');

    $warehouse->update(['name' => 'After Update']);

    $component->dispatch('warehouse-created');
    $component->dispatch('warehouse-updated');

    expect($component->html())->toContain('After Update');
});

test('warehouses index escapes user supplied content', function () {
    $user = User::factory()->create();
    $name = '<script>alert("xss")</script>';
    $address = '<img src=x onerror=alert(1)>';
    Warehouse::factory()->create(['name' => $name, 'address' => $address]);

    Livewire::actingAs($user)->test('livewire.warehouses.index')
        ->assertSee(e($name), false)
        ->assertSee(e($address), false)
        ->assertDontSee($name, false)
        ->assertDontSee($address, false);
});

test('a warehouse can be created', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test('livewire.warehouses.actions.create')
        ->set('code', 'WH-NEW')
        ->set('name', 'Annex')
        ->set('address', '9 Annex Road')
        ->set('note', 'Back room')
        ->set('isActive', false)
        ->call('create')
        ->assertDispatched('warehouse-created')
        ->assertHasNoErrors();

    $warehouse = Warehouse::where('code', 'WH-NEW')->firstOrFail();

    expect($warehouse->name)->toBe('Annex')
        ->and($warehouse->address)->toBe('9 Annex Road')
        ->and($warehouse->note)->toBe('Back room')
        ->and($warehouse->is_active)->toBeFalse();
});

test('warehouse creation rejects a duplicate code', function () {
    Warehouse::factory()->create(['code' => 'WH-TAKEN']);
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test('livewire.warehouses.actions.create')
        ->set('code', 'WH-TAKEN')
        ->set('name', 'Other')
        ->call('create')
        ->assertHasErrors(['code' => 'unique'])
        ->assertNotDispatched('warehouse-created');
});

test('warehouse creation rejects missing required fields', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test('livewire.warehouses.actions.create')
        ->set('code', '')
        ->set('name', '')
        ->call('create')
        ->assertHasErrors(['code' => 'required', 'name' => 'required'])
        ->assertNotDispatched('warehouse-created');
});

test('warehouse creation rejects a code longer than twenty characters', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test('livewire.warehouses.actions.create')
        ->set('code', str_repeat('X', 21))
        ->set('name', 'Long Code')
        ->call('create')
        ->assertHasErrors(['code' => 'max'])
        ->assertNotDispatched('warehouse-created');
});

test('a warehouse can be updated', function () {
    $user = User::factory()->create();
    $warehouse = Warehouse::factory()->create([
        'code' => 'WH-KEEP',
        'name' => 'Old Main',
        'is_active' => true,
    ]);

    Livewire::actingAs($user)
        ->test('livewire.warehouses.actions.update', ['warehouse' => $warehouse])
        ->assertSet('code', 'WH-KEEP')
        ->set('name', 'New Main')
        ->set('address', '77 New Road')
        ->set('note', 'Renovated')
        ->set('isActive', false)
        ->call('update')
        ->assertDispatched('warehouse-updated')
        ->assertHasNoErrors();

    expect($warehouse->refresh()->name)->toBe('New Main')
        ->and($warehouse->address)->toBe('77 New Road')
        ->and($warehouse->note)->toBe('Renovated')
        ->and($warehouse->is_active)->toBeFalse();
});

test('keeping its own code passes unique validation on warehouse update', function () {
    $user = User::factory()->create();
    $warehouse = Warehouse::factory()->create(['code' => 'WH-KEEP']);

    Livewire::actingAs($user)
        ->test('livewire.warehouses.actions.update', ['warehouse' => $warehouse])
        ->set('name', 'Renamed')
        ->call('update')
        ->assertDispatched('warehouse-updated')
        ->assertHasNoErrors();

    expect($warehouse->refresh()->code)->toBe('WH-KEEP');
});

test('warehouse update rejects another warehouses code', function () {
    $user = User::factory()->create();
    $warehouse = Warehouse::factory()->create(['code' => 'WH-KEEP']);
    Warehouse::factory()->create(['code' => 'WH-OTHER']);

    Livewire::actingAs($user)
        ->test('livewire.warehouses.actions.update', ['warehouse' => $warehouse])
        ->set('code', 'WH-OTHER')
        ->call('update')
        ->assertHasErrors(['code' => 'unique'])
        ->assertNotDispatched('warehouse-updated');
});

test('deactivating a warehouse hides it from new sale warehouse options', function () {
    $user = User::factory()->create();
    $warehouse = Warehouse::factory()->create(['name' => 'Old Store']);

    Livewire::actingAs($user)
        ->test('livewire.warehouses.index')
        ->call('toggleActive', $warehouse->id)
        ->assertDispatched('warehouse-updated');

    expect($warehouse->refresh()->is_active)->toBeFalse();

    $saleForm = Livewire::actingAs($user)->test('livewire.sales.create');

    expect(array_keys($saleForm->instance()->warehouseOptions()))->not->toContain($warehouse->id);
});

test('activating a warehouse restores it in new sale warehouse options', function () {
    $user = User::factory()->create();
    $warehouse = Warehouse::factory()->create([
        'name' => 'Returning Store',
        'is_active' => false,
    ]);

    Livewire::actingAs($user)
        ->test('livewire.warehouses.index')
        ->call('toggleActive', $warehouse->id)
        ->assertDispatched('warehouse-updated');

    expect($warehouse->refresh()->is_active)->toBeTrue();

    $saleForm = Livewire::actingAs($user)->test('livewire.sales.create');

    expect(array_keys($saleForm->instance()->warehouseOptions()))->toContain($warehouse->id);
});

test('warehouses show route exists, requires auth, and returns 404 for a missing id', function () {
    $warehouse = Warehouse::factory()->create();
    $user = User::factory()->create();

    expect(route('warehouses.show', $warehouse))->toBe(url('/warehouses/'.$warehouse->id));

    $this->get(route('warehouses.show', $warehouse))->assertRedirect();
    $this->actingAs($user)->get(route('warehouses.show', 999999))->assertNotFound();
});

test('warehouse show page renders details and sales summary', function () {
    $user = User::factory()->create();
    $warehouse = Warehouse::factory()->create([
        'code' => 'WH-SHOW',
        'name' => 'Depot West',
        'address' => '45 Depot Road',
        'note' => 'Loading bay',
    ]);
    Sale::factory()->for($warehouse)->create(['total_amount' => 123.45]);

    $component = Livewire::actingAs($user)
        ->test('livewire.warehouses.show', ['warehouse' => $warehouse])
        ->assertSee('WH-SHOW')
        ->assertSee('Depot West')
        ->assertSee('45 Depot Road')
        ->assertSee('Loading bay')
        ->assertSee(__('warehouses.active'))
        ->assertSee('123.45');

    expect($component->instance()->salesCount())->toBe(1)
        ->and($component->instance()->salesTotal())->toBe(123.45);
});

test('warehouse show page lists only its sales with customer status total and invoice link', function () {
    $user = User::factory()->create();
    $warehouse = Warehouse::factory()->create();
    $customer = Party::factory()->customer()->create(['name' => 'Acme Cafe']);
    $sale = Sale::factory()->for($warehouse)->for($customer)->create([
        'document_number' => 'INV-100',
        'total_amount' => 75.50,
        'status' => DocumentStatus::PARTIAL,
    ]);

    Livewire::actingAs($user)
        ->test('livewire.warehouses.show', ['warehouse' => $warehouse])
        ->assertSee('INV-100')
        ->assertSee('Acme Cafe')
        ->assertSee('75.50')
        ->assertSee(DocumentStatus::PARTIAL->label())
        ->assertSee(route('sales.invoice_preview', $sale));
});

test('warehouse show page labels a sale without a customer', function () {
    $user = User::factory()->create();
    $warehouse = Warehouse::factory()->create();
    Sale::factory()->for($warehouse)->create(['party_id' => null]);

    Livewire::actingAs($user)
        ->test('livewire.warehouses.show', ['warehouse' => $warehouse])
        ->assertSee(__('sales.no_customer'));
});

test('warehouse show page paginates sales and excludes other warehouses', function () {
    $user = User::factory()->create();
    $warehouse = Warehouse::factory()->create();
    $otherWarehouse = Warehouse::factory()->create();
    Sale::factory()->count(11)->for($warehouse)->create();
    Sale::factory()->for($otherWarehouse)->create(['document_number' => 'INV-OTHER']);

    $component = Livewire::actingAs($user)
        ->test('livewire.warehouses.show', ['warehouse' => $warehouse])
        ->assertDontSee('INV-OTHER');

    expect($component->instance()->sales()->total())->toBe(11)
        ->and($component->instance()->sales()->perPage())->toBe(10);
});

test('warehouse show page keeps historical sales for an inactive warehouse', function () {
    $user = User::factory()->create();
    $warehouse = Warehouse::factory()->create(['is_active' => false]);
    Sale::factory()->for($warehouse)->create(['document_number' => 'INV-OLD']);

    Livewire::actingAs($user)
        ->test('livewire.warehouses.show', ['warehouse' => $warehouse])
        ->assertSee(__('warehouses.inactive'))
        ->assertSee('INV-OLD');
});

test('warehouse show page escapes user supplied content and renders null fields', function () {
    $user = User::factory()->create();
    $name = '<script>alert("xss")</script>';
    $note = '<img src=x onerror=alert(1)>';
    $warehouse = Warehouse::factory()->create([
        'name' => $name,
        'address' => null,
        'note' => $note,
    ]);

    Livewire::actingAs($user)
        ->test('livewire.warehouses.show', ['warehouse' => $warehouse])
        ->assertSee(e($name), false)
        ->assertSee(e($note), false)
        ->assertDontSee($name, false)
        ->assertDontSee($note, false);
});

test('sidebar links to the warehouses index', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/dashboard')
        ->assertOk()
        ->assertSee(route('warehouses.index'))
        ->assertSee(__('dashboard.nav_warehouses'));
});
