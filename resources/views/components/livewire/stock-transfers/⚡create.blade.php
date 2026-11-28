<?php

use App\Enums\ProductType;
use App\Models\Product;
use App\Models\Warehouse;
use App\Support\RecordStockTransfer;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component {
    public int|string $productId = '';

    public int|string $sourceWarehouseId = '';

    public int|string $destinationWarehouseId = '';

    public string $quantity = '';

    public int|float|string|null $unitCost = null;

    public string $movementDate = '';

    public string $note = '';

    public bool $isOverride = false;

    public function mount(): void
    {
        $this->movementDate = today()->format('Y-m-d');
    }

    /**
     * @return array<int|string, string>
     */
    #[Computed]
    public function productOptions(): array
    {
        return ['' => __('stock_transfers.select_product')] + Product::query()
            ->where('is_active', true)
            ->where('type', ProductType::Product->value)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * @return array<int|string, string>
     */
    #[Computed]
    public function sourceWarehouseOptions(): array
    {
        return ['' => __('stock_transfers.select_source_warehouse')] + Warehouse::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * @return array<int|string, string>
     */
    #[Computed]
    public function destinationWarehouseOptions(): array
    {
        return ['' => __('stock_transfers.select_destination_warehouse')] + Warehouse::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * @return array<string, string>
     */
    protected function rules(): array
    {
        return [
            'productId' => ['required', 'integer', Rule::exists('products', 'id')->where(fn ($query) => $query
                ->where('is_active', true)
                ->where('type', ProductType::Product->value))],
            'sourceWarehouseId' => ['required', 'integer', Rule::exists('warehouses', 'id')->where('is_active', true)],
            'destinationWarehouseId' => ['required', 'integer', Rule::exists('warehouses', 'id')->where('is_active', true), 'different:sourceWarehouseId'],
            'quantity' => ['required', 'numeric', 'min:0.001'],
            'unitCost' => ['nullable', 'numeric', 'min:0'],
            'movementDate' => ['required', 'date'],
            'note' => ['nullable', 'string'],
            'isOverride' => ['boolean'],
        ];
    }

    public function save(): void
    {
        $this->validate();

        try {
            $transfer = RecordStockTransfer::execute([
                'product_id' => (int) $this->productId,
                'source_warehouse_id' => (int) $this->sourceWarehouseId,
                'destination_warehouse_id' => (int) $this->destinationWarehouseId,
                'quantity' => $this->quantity,
                'unit_cost' => $this->unitCost !== '' ? $this->unitCost : null,
                'note' => $this->note !== '' ? $this->note : null,
                'movement_date' => $this->movementDate,
                'is_override' => $this->isOverride,
                'created_by' => Auth::id(),
            ]);
        } catch (ValidationException $exception) {
            /** @var array<string, string> $fieldMap */
            $fieldMap = [
                'product_id' => 'productId',
                'source_warehouse_id' => 'sourceWarehouseId',
                'destination_warehouse_id' => 'destinationWarehouseId',
                'unit_cost' => 'unitCost',
                'movement_date' => 'movementDate',
                'is_override' => 'isOverride',
            ];

            foreach ($exception->errors() as $field => $messages) {
                foreach ($messages as $message) {
                    $this->addError($fieldMap[$field] ?? $field, $message);
                }
            }

            return;
        }

        $this->redirectRoute('stock-transfers.preview', ['stockTransfer' => $transfer], navigate: true);
    }
};
?>

<div class="mx-auto max-w-3xl space-y-6">
    <form wire:submit="save">
        <x-page-header :title="__('stock_transfers.create_title')" :subtitle="__('stock_transfers.create_subtitle')">
            <x-slot:actions>
                <x-button type="submit" wire:loading.attr="disabled">
                    {{ __('stock_transfers.save') }}
                </x-button>
            </x-slot:actions>
        </x-page-header>

        <x-card :title="__('stock_transfers.details')">
            <div class="grid grid-cols-1 gap-4 p-5 sm:grid-cols-2">
                <x-form.select name="productId" wire:model="productId" :label="__('stock_transfers.product')"
                    :options="$this->productOptions" :selected="$productId" />
                <x-form.select name="sourceWarehouseId" wire:model="sourceWarehouseId" :label="__('stock_transfers.source_warehouse')"
                    :options="$this->sourceWarehouseOptions" :selected="$sourceWarehouseId" />
                <x-form.select name="destinationWarehouseId" wire:model="destinationWarehouseId" :label="__('stock_transfers.destination_warehouse')"
                    :options="$this->destinationWarehouseOptions" :selected="$destinationWarehouseId" />
                <x-form.input type="number" step="0.001" min="0.001" name="quantity" wire:model="quantity"
                    :label="__('stock_transfers.quantity')" />
                <x-form.input type="number" step="0.01" min="0" name="unitCost" wire:model="unitCost"
                    :label="__('stock_transfers.unit_cost')" :value="$unitCost ?? ''" />
                <x-form.input type="date" name="movementDate" wire:model="movementDate" :value="$movementDate"
                    :label="__('stock_transfers.date')" />
                <div class="flex items-end pb-2">
                    <x-form.checkbox name="isOverride" wire:model="isOverride" :label="__('stock_transfers.is_override')"
                        :checked="$isOverride" />
                </div>
                <div class="sm:col-span-2">
                    <x-form.textarea name="note" wire:model="note" :label="__('stock_transfers.note')"
                        :help="__('stock_transfers.note_help')" :value="$note" />
                </div>
            </div>
        </x-card>
    </form>
</div>
