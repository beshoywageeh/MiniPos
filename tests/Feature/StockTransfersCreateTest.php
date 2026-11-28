<?php

use App\Enums\MovementType;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function newTransferPayload(array $overrides = []): array
{
    return array_merge([
        'productId' => Product::factory()->create()->id,
        'sourceWarehouseId' => Warehouse::factory()->create()->id,
        'destinationWarehouseId' => Warehouse::factory()->create()->id,
        'quantity' => '2',
        'unitCost' => null,
        'movementDate' => today()->toDateString(),
        'note' => 'Transfer test note.',
        'isOverride' => false,
    ], $overrides);
}

test('guests are redirected from the new transfer form', function () {
    $this->get(route('stock-transfers.create'))->assertRedirect(route('login'));
});

test('new transfer form defaults dates and offers only active physical products and warehouses', function () {
    $user = User::factory()->create();
    Product::factory()->create(['name' => 'Active Transfer Item']);
    Product::factory()->create(['name' => 'Retired Transfer Item', 'is_active' => false]);
    Product::factory()->service()->create(['name' => 'Transfer Service']);
    Warehouse::factory()->create(['name' => 'Active Transfer Warehouse']);
    Warehouse::factory()->create(['name' => 'Retired Transfer Warehouse', 'is_active' => false]);

    $component = Livewire::actingAs($user)->test('livewire.stock-transfers.create');

    expect($component->instance()->movementDate)->toBe(today()->format('Y-m-d'));

    $component->assertSee('Active Transfer Item')
        ->assertSee('Active Transfer Warehouse')
        ->assertDontSee('Retired Transfer Item')
        ->assertDontSee('Transfer Service')
        ->assertDontSee('Retired Transfer Warehouse');
});

test('empty new transfer shows validation errors and saves nothing', function () {
    Livewire::actingAs(User::factory()->create())->test('livewire.stock-transfers.create')
        ->set('productId', '')
        ->set('sourceWarehouseId', '')
        ->set('destinationWarehouseId', '')
        ->set('quantity', '')
        ->set('movementDate', '')
        ->call('save')
        ->assertHasErrors([
            'productId' => 'required',
            'sourceWarehouseId' => 'required',
            'destinationWarehouseId' => 'required',
            'quantity' => 'required',
            'movementDate' => 'required',
        ]);

    expect(StockTransfer::query()->count())->toBe(0)
        ->and(StockMovement::query()->count())->toBe(0);
});

test('saving a transfer redirects to its printable preview', function () {
    $user = User::factory()->create();
    $product = Product::factory()->create(['purchase_price' => 2.50]);
    $source = Warehouse::factory()->create();
    $destination = Warehouse::factory()->create();

    StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $source->id,
        'movement_type' => MovementType::IN->value,
        'quantity' => 10,
    ]);

    $component = Livewire::actingAs($user)->test('livewire.stock-transfers.create')
        ->set(newTransferPayload([
            'productId' => $product->id,
            'sourceWarehouseId' => $source->id,
            'destinationWarehouseId' => $destination->id,
        ]))
        ->call('save')
        ->assertHasNoErrors();

    $transfer = StockTransfer::query()->sole();

    expect($transfer->document_number)->toBe('STTRF-000001')
        ->and($transfer->created_by)->toBe($user->id)
        ->and((float) $transfer->unit_cost)->toBe(2.5)
        ->and($transfer->sourceMovement)->not->toBeNull()
        ->and($transfer->destinationMovement)->not->toBeNull();

    $component->assertRedirect(route('stock-transfers.preview', $transfer));
});

test('insufficient stock error is attached to the quantity field and saves nothing', function () {
    $user = User::factory()->create();
    $product = Product::factory()->create();
    $source = Warehouse::factory()->create();
    $destination = Warehouse::factory()->create();

    StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $source->id,
        'movement_type' => MovementType::IN->value,
        'quantity' => 1,
    ]);

    Livewire::actingAs($user)->test('livewire.stock-transfers.create')
        ->set(newTransferPayload([
            'productId' => $product->id,
            'sourceWarehouseId' => $source->id,
            'destinationWarehouseId' => $destination->id,
        ]))
        ->call('save')
        ->assertHasErrors('quantity');

    expect(StockTransfer::query()->count())->toBe(0)
        ->and(StockMovement::query()->count())->toBe(1);
});

test('source and destination warehouses must differ', function () {
    $warehouse = Warehouse::factory()->create();

    Livewire::actingAs(User::factory()->create())->test('livewire.stock-transfers.create')
        ->set(newTransferPayload([
            'sourceWarehouseId' => $warehouse->id,
            'destinationWarehouseId' => $warehouse->id,
        ]))
        ->call('save')
        ->assertHasErrors('destinationWarehouseId');

    expect(StockTransfer::query()->count())->toBe(0);
});
