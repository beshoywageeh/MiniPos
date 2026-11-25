<?php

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
