<?php

namespace App\Support;

use App\Enums\MovementType;
use App\Enums\ProductType;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\Warehouse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class RecordStockTransfer
{
    public function __construct(public StockMovementRecorder $recorder) {}

    /**
     * @param  array{product_id: int, source_warehouse_id: int, destination_warehouse_id: int, quantity: string|float|int, unit_cost?: string|float|int|null, note?: ?string, movement_date: string, is_override?: bool, created_by?: ?int}  $attributes
     */
    public static function execute(array $attributes): StockTransfer
    {
        return app(static::class)->record($attributes);
    }

    /**
     * @param  array{product_id: int, source_warehouse_id: int, destination_warehouse_id: int, quantity: string|float|int, unit_cost?: string|float|int|null, note?: ?string, movement_date: string, is_override?: bool, created_by?: ?int}  $attributes
     */
    public function record(array $attributes): StockTransfer
    {
        $validated = Validator::make($attributes, [
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'source_warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'destination_warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'quantity' => ['required', 'numeric', 'min:0.001'],
            'unit_cost' => ['nullable', 'numeric', 'min:0'],
            'note' => ['nullable', 'string'],
            'movement_date' => ['required', 'date'],
            'is_override' => ['boolean'],
            'created_by' => ['nullable', 'integer', 'exists:users,id'],
        ])->validate();

        /** @var Product $product */
        $product = Product::query()->findOrFail($validated['product_id']);
        /** @var Warehouse $sourceWarehouse */
        $sourceWarehouse = Warehouse::query()->findOrFail($validated['source_warehouse_id']);
        /** @var Warehouse $destinationWarehouse */
        $destinationWarehouse = Warehouse::query()->findOrFail($validated['destination_warehouse_id']);

        if (! $product->is_active) {
            throw ValidationException::withMessages([
                'product_id' => __('validation.in', ['attribute' => 'product']),
            ]);
        }

        if ($product->type !== ProductType::Product) {
            throw ValidationException::withMessages([
                'product_id' => __('stock_transfers.service_product'),
            ]);
        }

        foreach (['source_warehouse_id' => $sourceWarehouse, 'destination_warehouse_id' => $destinationWarehouse] as $field => $warehouse) {
            if (! $warehouse->is_active) {
                throw ValidationException::withMessages([
                    $field => __('validation.in', ['attribute' => $field]),
                ]);
            }
        }

        if ($sourceWarehouse->id === $destinationWarehouse->id) {
            throw ValidationException::withMessages([
                'destination_warehouse_id' => __('stock_transfers.same_warehouse'),
            ]);
        }

        $isOverride = (bool) ($validated['is_override'] ?? false);
        $note = $validated['note'] ?? null;

        if ($isOverride && trim((string) $note) === '') {
            throw ValidationException::withMessages([
                'note' => __('stock_transfers.override_note_required'),
            ]);
        }

        $quantity = (float) $validated['quantity'];
        $unitCost = (float) ($validated['unit_cost'] ?? $product->purchase_price);
        $createdBy = $validated['created_by'] ?? Auth::id();

        return DB::transaction(function () use (
            $product,
            $sourceWarehouse,
            $destinationWarehouse,
            $quantity,
            $unitCost,
            $note,
            $validated,
            $isOverride,
            $createdBy,
        ): StockTransfer {
            foreach (collect([$sourceWarehouse->id, $destinationWarehouse->id])->sort()->all() as $warehouseId) {
                StockMovement::query()
                    ->where('product_id', $product->id)
                    ->where('warehouse_id', $warehouseId)
                    ->lockForUpdate()
                    ->get(['id']);
            }

            if (! $isOverride && $quantity > $this->recorder->availableStock($product, $sourceWarehouse)) {
                throw ValidationException::withMessages([
                    'quantity' => __('stock_transfers.insufficient_stock'),
                ]);
            }

            $transfer = StockTransfer::query()->create([
                'document_number' => DocumentNumber::next('stock_transfer'),
                'product_id' => $product->id,
                'source_warehouse_id' => $sourceWarehouse->id,
                'destination_warehouse_id' => $destinationWarehouse->id,
                'quantity' => $quantity,
                'unit_cost' => $unitCost,
                'note' => $note,
                'is_override' => $isOverride,
                'movement_date' => $validated['movement_date'],
                'created_by' => $createdBy,
            ]);

            $movementAttributes = [
                'product' => $product,
                'quantity' => $quantity,
                'unit_cost' => $unitCost,
                'reference_type' => StockTransfer::class,
                'reference_id' => $transfer->id,
                'note' => $note,
                'movement_date' => $validated['movement_date'],
                'created_by' => $createdBy,
                'is_override' => $isOverride,
            ];

            $this->recorder->record([
                ...$movementAttributes,
                'warehouse' => $sourceWarehouse,
                'movement_type' => MovementType::OUT,
            ]);

            $this->recorder->record([
                ...$movementAttributes,
                'warehouse' => $destinationWarehouse,
                'movement_type' => MovementType::IN,
            ]);

            return $transfer;
        });
    }
}
