<?php

use App\Models\Product;
use App\Models\StockTransfer;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('guests are redirected from the stock transfer index', function () {
    $this->get(route('stock-transfers.index'))->assertRedirect(route('login'));
});

test('transfer index lists saved documents', function () {
    $user = User::factory()->create(['name' => 'Transfer Recorder']);
    $product = Product::factory()->create(['name' => 'Indexed Widget']);
    $source = Warehouse::factory()->create(['name' => 'Indexed Source']);
    $destination = Warehouse::factory()->create(['name' => 'Indexed Destination']);

    StockTransfer::factory()->create([
        'document_number' => 'STTRF-INDEX-1',
        'product_id' => $product->id,
        'source_warehouse_id' => $source->id,
        'destination_warehouse_id' => $destination->id,
        'quantity' => 3.5,
        'unit_cost' => 2.25,
        'note' => 'Indexed note',
        'is_override' => true,
        'movement_date' => '2026-11-20',
        'created_by' => $user->id,
    ]);

    Livewire::actingAs($user)->test('livewire.stock-transfers.index')
        ->assertSee('2026-11-20')
        ->assertSee('STTRF-INDEX-1')
        ->assertSee('Indexed Widget')
        ->assertSee('Indexed Source')
        ->assertSee('Indexed Destination')
        ->assertSee('3.500')
        ->assertSee('2.25')
        ->assertSee('Indexed note')
        ->assertSee('Transfer Recorder')
        ->assertSee(__('stock_transfers.override_yes'))
        ->assertSeeHtml('href="'.route('stock-transfers.preview', StockTransfer::query()->sole()).'"');
});

test('transfer filters include and exclude documents', function () {
    $user = User::factory()->create();
    $source = Warehouse::factory()->create(['name' => 'Filter Source']);
    $destination = Warehouse::factory()->create(['name' => 'Filter Destination']);
    $product = Product::factory()->create(['name' => 'Filter Widget']);

    StockTransfer::factory()->create([
        'product_id' => $product->id,
        'source_warehouse_id' => $source->id,
        'destination_warehouse_id' => $destination->id,
        'movement_date' => '2026-11-15',
    ]);
    StockTransfer::factory()->create([
        'product_id' => Product::factory()->create(['name' => 'Other Widget'])->id,
        'source_warehouse_id' => Warehouse::factory()->create(['name' => 'Other Source'])->id,
        'destination_warehouse_id' => Warehouse::factory()->create(['name' => 'Other Destination'])->id,
        'movement_date' => '2026-11-25',
    ]);

    $component = Livewire::actingAs($user)->test('livewire.stock-transfers.index');

    $component->set('search', 'Filter Widget')
        ->assertSee('Filter Widget')
        ->assertDontSee('Other Widget')
        ->set('search', '')
        ->set('sourceWarehouse', (string) $source->id)
        ->assertSee('Filter Widget')
        ->assertDontSee('Other Widget')
        ->set('sourceWarehouse', '')
        ->set('dateFrom', '2026-11-01')
        ->set('dateTo', '2026-11-20')
        ->assertSee('2026-11-15')
        ->assertDontSee('2026-11-25');
});

test('transfer search matches product SKU', function () {
    $user = User::factory()->create();
    $matchingProduct = Product::factory()->create(['sku' => 'SKU-TRANSFER-INDEX']);
    $otherProduct = Product::factory()->create(['sku' => 'SKU-TRANSFER-OTHER']);

    StockTransfer::factory()->create([
        'document_number' => 'STTRF-SKU-1',
        'product_id' => $matchingProduct->id,
    ]);
    StockTransfer::factory()->create([
        'document_number' => 'STTRF-SKU-2',
        'product_id' => $otherProduct->id,
    ]);

    Livewire::actingAs($user)->test('livewire.stock-transfers.index')
        ->set('search', 'SKU-TRANSFER-INDEX')
        ->assertSee('STTRF-SKU-1')
        ->assertDontSee('STTRF-SKU-2');
});

test('transfer index paginates at ten', function () {
    $user = User::factory()->create();

    foreach (range(0, 10) as $index) {
        StockTransfer::factory()->create([
            'document_number' => sprintf('STTRF-PAGE-%02d', $index),
            'movement_date' => now()->subDays(10 - $index)->toDateString(),
        ]);
    }

    $component = Livewire::actingAs($user)->test('livewire.stock-transfers.index');

    $component->assertSee('STTRF-PAGE-10')->assertDontSee('STTRF-PAGE-00');
    $component->call('gotoPage', 2)->assertSee('STTRF-PAGE-00');
});

test('sidebar links to the stock transfer index', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('stock-transfers.index'))
        ->assertOk()
        ->assertSeeHtml('href="'.route('stock-transfers.index').'"')
        ->assertSee(__('dashboard.nav_stock_transfers'));
});
