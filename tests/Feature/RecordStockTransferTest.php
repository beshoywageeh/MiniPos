<?php

use App\Enums\MovementType;
use App\Models\DocumentSequence;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\RecordStockTransfer;
use App\Support\StockMovementRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function transferAttributes(array $overrides = []): array
{
    return array_merge([
        'product_id' => Product::factory()->create()->id,
        'source_warehouse_id' => Warehouse::factory()->create()->id,
        'destination_warehouse_id' => Warehouse::factory()->create()->id,
        'quantity' => '2',
        'note' => null,
        'movement_date' => today()->toDateString(),
        'is_override' => false,
        'created_by' => User::factory()->create()->id,
    ], $overrides);
}

test('transfer creates a numbered document and paired movements', function () {
    $product = Product::factory()->create(['purchase_price' => 2.50]);
    $source = Warehouse::factory()->create();
    $destination = Warehouse::factory()->create();

    StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $source->id,
        'movement_type' => MovementType::IN->value,
        'quantity' => 10,
    ]);

    $transfer = RecordStockTransfer::execute(transferAttributes([
        'product_id' => $product->id,
        'source_warehouse_id' => $source->id,
        'destination_warehouse_id' => $destination->id,
        'quantity' => '3',
        'note' => 'Restocking the branch.',
    ]));

    expect($transfer->document_number)->toBe('STTRF-000001')
        ->and((float) $transfer->unit_cost)->toBe(2.5)
        ->and($transfer->is_override)->toBeFalse();

    $out = $transfer->sourceMovement;
    $in = $transfer->destinationMovement;

    expect($out->movement_type)->toBe(MovementType::OUT->value)
        ->and((float) $out->balance_after)->toBe(7.0)
        ->and($in->movement_type)->toBe(MovementType::IN->value)
        ->and((float) $in->balance_after)->toBe(3.0)
        ->and((float) $out->unit_cost)->toBe(2.5)
        ->and((float) $in->unit_cost)->toBe(2.5)
        ->and($out->reference_type)->toBe(StockTransfer::class)
        ->and($out->reference_id)->toBe($transfer->id)
        ->and($in->reference_id)->toBe($transfer->id)
        ->and($out->note)->toBe('Restocking the branch.');
});

test('transfer numbers follow the stock transfer sequence', function () {
    $product = Product::factory()->create();
    $source = Warehouse::factory()->create();
    $destination = Warehouse::factory()->create();

    StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $source->id,
        'movement_type' => MovementType::IN->value,
        'quantity' => 10,
    ]);

    $attributes = transferAttributes([
        'product_id' => $product->id,
        'source_warehouse_id' => $source->id,
        'destination_warehouse_id' => $destination->id,
    ]);

    RecordStockTransfer::execute($attributes);
    RecordStockTransfer::execute($attributes);

    expect(StockTransfer::query()->orderBy('id')->pluck('document_number')->all())
        ->toBe(['STTRF-000001', 'STTRF-000002']);
});

test('insufficient source stock is rejected without writes', function () {
    $product = Product::factory()->create();
    $source = Warehouse::factory()->create();
    $destination = Warehouse::factory()->create();

    StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $source->id,
        'movement_type' => MovementType::IN->value,
        'quantity' => 1,
    ]);

    try {
        RecordStockTransfer::execute(transferAttributes([
            'product_id' => $product->id,
            'source_warehouse_id' => $source->id,
            'destination_warehouse_id' => $destination->id,
            'quantity' => '2',
        ]));
        $this->fail('Expected an insufficient-stock validation error.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('quantity');
    }

    expect(StockTransfer::query()->count())->toBe(0)
        ->and(StockMovement::query()->count())->toBe(1)
        ->and(DocumentSequence::query()->where('document_type', 'stock_transfer')->sole()->next_number)->toBe(1);
});

test('override with a note allows negative source stock and flags both legs', function () {
    $product = Product::factory()->create();
    $source = Warehouse::factory()->create();
    $destination = Warehouse::factory()->create();

    $transfer = RecordStockTransfer::execute(transferAttributes([
        'product_id' => $product->id,
        'source_warehouse_id' => $source->id,
        'destination_warehouse_id' => $destination->id,
        'is_override' => true,
        'note' => 'Approved by the manager.',
    ]));

    expect($transfer->is_override)->toBeTrue()
        ->and($transfer->sourceMovement->is_override)->toBeTrue()
        ->and($transfer->destinationMovement->is_override)->toBeTrue()
        ->and((float) $transfer->sourceMovement->balance_after)->toBe(-2.0)
        ->and((float) $transfer->destinationMovement->balance_after)->toBe(2.0);
});

test('override without a note is rejected', function () {
    try {
        RecordStockTransfer::execute(transferAttributes(['is_override' => true, 'note' => '']));
        $this->fail('Expected an override-note validation error.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('note');
    }

    expect(StockTransfer::query()->count())->toBe(0)
        ->and(StockMovement::query()->count())->toBe(0);
});

test('same source and destination warehouses are rejected', function () {
    $warehouse = Warehouse::factory()->create();

    try {
        RecordStockTransfer::execute(transferAttributes([
            'source_warehouse_id' => $warehouse->id,
            'destination_warehouse_id' => $warehouse->id,
        ]));
        $this->fail('Expected a same-warehouse validation error.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('destination_warehouse_id');
    }

    expect(StockTransfer::query()->count())->toBe(0);
});

test('service products cannot be transferred', function () {
    $service = Product::factory()->service()->create();

    try {
        RecordStockTransfer::execute(transferAttributes(['product_id' => $service->id]));
        $this->fail('Expected a service-product validation error.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('product_id');
    }

    expect(StockTransfer::query()->count())->toBe(0);
});

test('inactive products cannot be transferred', function () {
    $inactiveProduct = Product::factory()->create(['is_active' => false]);

    try {
        RecordStockTransfer::execute(transferAttributes(['product_id' => $inactiveProduct->id]));
        $this->fail('Expected an inactive-product validation error.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('product_id');
    }

    expect(StockTransfer::query()->count())->toBe(0)
        ->and(StockMovement::query()->count())->toBe(0);
});

test('zero and negative quantities are rejected', function (string $quantity) {
    try {
        RecordStockTransfer::execute(transferAttributes(['quantity' => $quantity]));
        $this->fail('Expected a quantity validation error.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('quantity');
    }

    expect(StockTransfer::query()->count())->toBe(0);
})->with(['zero' => ['0'], 'negative' => ['-1']]);

test('inactive warehouses are rejected', function (string $field) {
    $inactive = Warehouse::factory()->create(['is_active' => false]);
    $attributes = transferAttributes();
    $attributes[$field] = $inactive->id;

    try {
        RecordStockTransfer::execute($attributes);
        $this->fail('Expected an inactive-warehouse validation error.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey($field);
    }

    expect(StockTransfer::query()->count())->toBe(0);
})->with(['source' => ['source_warehouse_id'], 'destination' => ['destination_warehouse_id']]);

test('whitespace-only override note is rejected', function () {
    try {
        RecordStockTransfer::execute(transferAttributes(['is_override' => true, 'note' => '   ']));
        $this->fail('Expected an override-note validation error.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('note');
    }

    expect(StockTransfer::query()->count())->toBe(0);
});

test('failed destination movement rolls back the transfer', function () {
    $product = Product::factory()->create();
    $source = Warehouse::factory()->create();
    $destination = Warehouse::factory()->create();

    StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $source->id,
        'movement_type' => MovementType::IN->value,
        'quantity' => 5,
    ]);

    $realRecorder = app(StockMovementRecorder::class);
    $recordCalls = 0;

    $this->mock(StockMovementRecorder::class, function ($mock) use ($realRecorder, &$recordCalls): void {
        $mock->shouldReceive('availableStock')->andReturn(5.0);
        $mock->shouldReceive('record')->twice()->andReturnUsing(function (array $attributes) use ($realRecorder, &$recordCalls) {
            $recordCalls++;

            if ($recordCalls === 2) {
                throw new RuntimeException('Destination write failed.');
            }

            return $realRecorder->record($attributes);
        });
    });

    try {
        RecordStockTransfer::execute(transferAttributes([
            'product_id' => $product->id,
            'source_warehouse_id' => $source->id,
            'destination_warehouse_id' => $destination->id,
        ]));
        $this->fail('Expected the destination movement to fail.');
    } catch (RuntimeException) {
        expect($recordCalls)->toBe(2);
    }

    expect(StockTransfer::query()->count())->toBe(0)
        ->and(StockMovement::query()->count())->toBe(1)
        ->and(DocumentSequence::query()->where('document_type', 'stock_transfer')->sole()->next_number)->toBe(1);
});
