<?php

use App\Enums\MovementType;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * @param  array{product_name?: string, note?: string}  $overrides
 * @return array{transfer: StockTransfer, product: Product, source: Warehouse, destination: Warehouse, user: User}
 */
function previewTransfer(array $overrides = []): array
{
    $user = User::factory()->create(['name' => 'Transfer Recorder']);
    $product = Product::factory()->create(['name' => $overrides['product_name'] ?? 'Preview Widget']);
    $source = Warehouse::factory()->create(['name' => 'Source Warehouse']);
    $destination = Warehouse::factory()->create(['name' => 'Destination Warehouse']);
    $note = $overrides['note'] ?? 'Approved transfer.';

    $transfer = StockTransfer::factory()->create([
        'document_number' => 'STTRF-PREVIEW',
        'product_id' => $product->id,
        'source_warehouse_id' => $source->id,
        'destination_warehouse_id' => $destination->id,
        'quantity' => 4,
        'unit_cost' => 2.5,
        'note' => $note,
        'is_override' => true,
        'created_by' => $user->id,
    ]);

    StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $source->id,
        'movement_type' => MovementType::OUT->value,
        'quantity' => 4,
        'unit_cost' => 2.5,
        'balance_after' => 9,
        'reference_type' => StockTransfer::class,
        'reference_id' => $transfer->id,
        'note' => $note,
        'is_override' => true,
        'movement_date' => $transfer->movement_date,
        'created_by' => $user->id,
    ]);

    StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $destination->id,
        'movement_type' => MovementType::IN->value,
        'quantity' => 4,
        'unit_cost' => 2.5,
        'balance_after' => 5,
        'reference_type' => StockTransfer::class,
        'reference_id' => $transfer->id,
        'note' => $note,
        'is_override' => true,
        'movement_date' => $transfer->movement_date,
        'created_by' => $user->id,
    ]);

    return ['transfer' => $transfer, 'product' => $product, 'source' => $source, 'destination' => $destination, 'user' => $user];
}

test('guests are redirected from the stock transfer preview', function () {
    $transfer = previewTransfer()['transfer'];

    $this->get(route('stock-transfers.preview', $transfer))
        ->assertRedirect(route('login'));
});

test('stock transfer preview renders the saved document', function () {
    ['transfer' => $transfer, 'user' => $user] = previewTransfer();

    Settings::set('company_name', 'Preview Store');
    Settings::set('company_address', '12 Stock Lane');
    Settings::set('company_phone', '555-1234');
    Settings::set('invoice_footer', 'Transfer footer.');

    $this->actingAs($user)->get(route('stock-transfers.preview', $transfer))
        ->assertOk()
        ->assertSee('STTRF-PREVIEW')
        ->assertSee('Preview Widget')
        ->assertSee('Source Warehouse')
        ->assertSee('Destination Warehouse')
        ->assertSee(__('stock_transfers.movement_out'))
        ->assertSee(__('stock_transfers.movement_in'))
        ->assertSee('4.000')
        ->assertSee('2.50')
        ->assertSee('9.000')
        ->assertSee('5.000')
        ->assertSee(__('stock_transfers.override_yes'))
        ->assertSee('Approved transfer.')
        ->assertSee('Transfer Recorder')
        ->assertSee('Preview Store')
        ->assertSee('12 Stock Lane')
        ->assertSee('555-1234')
        ->assertSee('Transfer footer.');
});

test('missing stock transfer returns 404', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('stock-transfers.preview', 999999))
        ->assertNotFound();
});

test('user-supplied text is escaped in the preview', function () {
    ['transfer' => $transfer, 'user' => $user] = previewTransfer([
        'product_name' => '<script>alert(1)</script>',
        'note' => '<script>alert(2)</script>',
    ]);

    $this->actingAs($user)->get(route('stock-transfers.preview', $transfer))
        ->assertOk()
        ->assertDontSeeHtml('<script>alert(1)</script>')
        ->assertDontSeeHtml('<script>alert(2)</script>')
        ->assertSeeHtml('&lt;script&gt;alert(1)&lt;/script&gt;')
        ->assertSeeHtml('&lt;script&gt;alert(2)&lt;/script&gt;');
});
