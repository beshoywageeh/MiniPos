<?php

use App\Models\StockTransfer;
use App\Models\Warehouse;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component {
    use WithPagination;

    #[Url]
    public string $search = '';

    #[Url]
    public string $sourceWarehouse = '';

    #[Url]
    public string $destinationWarehouse = '';

    #[Url]
    public string $dateFrom = '';

    #[Url]
    public string $dateTo = '';

    /**
     * @param  mixed  $value
     */
    public function updating(string $name, mixed $value): void
    {
        if (in_array($name, ['search', 'sourceWarehouse', 'destinationWarehouse', 'dateFrom', 'dateTo'], true)) {
            $this->resetPage();
        }
    }

    /**
     * @return array<int|string, string>
     */
    #[Computed]
    public function sourceWarehouseOptions(): array
    {
        return ['' => __('stock_transfers.all_sources')]
            + Warehouse::query()->orderBy('name')->pluck('name', 'id')->all();
    }

    /**
     * @return array<int|string, string>
     */
    #[Computed]
    public function destinationWarehouseOptions(): array
    {
        return ['' => __('stock_transfers.all_destinations')]
            + Warehouse::query()->orderBy('name')->pluck('name', 'id')->all();
    }

    #[Computed]
    public function transfers(): LengthAwarePaginator
    {
        $search = $this->search;

        return StockTransfer::query()
            ->with(['product', 'sourceWarehouse', 'destinationWarehouse', 'creator'])
            ->when($search !== '', fn ($query) => $query->where(function ($query) use ($search) {
                $query->where('document_number', 'like', "%{$search}%")
                    ->orWhereHas('product', fn ($query) => $query
                        ->where('name', 'like', "%{$search}%")
                        ->orWhere('code', 'like', "%{$search}%")
                        ->orWhere('sku', 'like', "%{$search}%"))
                    ->orWhereHas('sourceWarehouse', fn ($query) => $query->where('name', 'like', "%{$search}%"))
                    ->orWhereHas('destinationWarehouse', fn ($query) => $query->where('name', 'like', "%{$search}%"));
            }))
            ->when($this->sourceWarehouse !== '', fn ($query) => $query->where('source_warehouse_id', $this->sourceWarehouse))
            ->when($this->destinationWarehouse !== '', fn ($query) => $query->where('destination_warehouse_id', $this->destinationWarehouse))
            ->when($this->dateFrom !== '', fn ($query) => $query->whereDate('movement_date', '>=', $this->dateFrom))
            ->when($this->dateTo !== '', fn ($query) => $query->whereDate('movement_date', '<=', $this->dateTo))
            ->latest('movement_date')
            ->latest('id')
            ->paginate(10);
    }
};
?>

<div class="mx-auto max-w-7xl space-y-6">
    <x-page-header :title="__('stock_transfers.index_title')" :subtitle="__('stock_transfers.subtitle')">
        <x-slot:actions>
            <x-button :href="route('stock-transfers.create')">
                {{ __('stock_transfers.new_transfer') }}
            </x-button>
        </x-slot:actions>
    </x-page-header>

    <x-card>
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            <x-form.input name="search" wire:model.live.debounce.300ms="search" :label="__('general.search')"
                :placeholder="__('stock_transfers.search_placeholder')" />
            <x-form.select name="sourceWarehouse" wire:model.live="sourceWarehouse" :label="__('stock_transfers.source_warehouse')"
                :options="$this->sourceWarehouseOptions" :selected="$sourceWarehouse" />
            <x-form.select name="destinationWarehouse" wire:model.live="destinationWarehouse" :label="__('stock_transfers.destination_warehouse')"
                :options="$this->destinationWarehouseOptions" :selected="$destinationWarehouse" />
            <x-form.input type="date" name="dateFrom" wire:model.live="dateFrom" :label="__('stock_transfers.date_from')" />
            <x-form.input type="date" name="dateTo" wire:model.live="dateTo" :label="__('stock_transfers.date_to')" />
        </div>
    </x-card>

    <x-card>
        <x-table>
            @slot('head')
                <tr>
                    <x-table.th>{{ __('stock_transfers.date') }}</x-table.th>
                    <x-table.th>{{ __('stock_transfers.document_number') }}</x-table.th>
                    <x-table.th>{{ __('stock_transfers.product') }}</x-table.th>
                    <x-table.th>{{ __('stock_transfers.source') }}</x-table.th>
                    <x-table.th>{{ __('stock_transfers.destination') }}</x-table.th>
                    <x-table.th align="right">{{ __('stock_transfers.quantity') }}</x-table.th>
                    <x-table.th align="right">{{ __('stock_transfers.unit_cost') }}</x-table.th>
                    <x-table.th>{{ __('stock_transfers.created_by') }}</x-table.th>
                    <x-table.th>{{ __('stock_transfers.note') }}</x-table.th>
                    <x-table.th>{{ __('stock_transfers.status') }}</x-table.th>
                </tr>
            @endslot
            @forelse ($this->transfers as $transfer)
                <tr class="transition hover:bg-slate-50" wire:key="stock-transfer-{{ $transfer->id }}">
                    <x-table.td class="whitespace-nowrap text-slate-500">
                        {{ $transfer->movement_date }}
                    </x-table.td>
                    <x-table.td class="font-medium text-slate-900">
                        <a href="{{ route('stock-transfers.preview', $transfer) }}" wire:navigate
                            class="text-indigo-600 hover:text-indigo-800 hover:underline">
                            {{ $transfer->document_number }}
                        </a>
                    </x-table.td>
                    <x-table.td class="text-slate-600">
                        {{ $transfer->product?->name ?? '—' }}
                        @if ($transfer->product?->code)
                            <span class="text-slate-400">({{ $transfer->product->code }})</span>
                        @endif
                    </x-table.td>
                    <x-table.td>
                        <span class="text-slate-600">{{ $transfer->sourceWarehouse?->name ?? '—' }}</span>
                        <x-badge color="amber">{{ __('stock_transfers.movement_out') }}</x-badge>
                    </x-table.td>
                    <x-table.td>
                        <span class="text-slate-600">{{ $transfer->destinationWarehouse?->name ?? '—' }}</span>
                        <x-badge color="emerald">{{ __('stock_transfers.movement_in') }}</x-badge>
                    </x-table.td>
                    <x-table.td align="right" class="text-slate-600">{{ number_format((float) $transfer->quantity, 3) }}</x-table.td>
                    <x-table.td align="right" class="text-slate-600">{{ number_format((float) $transfer->unit_cost, 2) }}</x-table.td>
                    <x-table.td class="text-slate-600">{{ $transfer->creator?->name ?? '—' }}</x-table.td>
                    <x-table.td class="text-slate-500">{{ $transfer->note ?? '—' }}</x-table.td>
                    <x-table.td>
                        @if ($transfer->is_override)
                            <x-badge color="rose">{{ __('stock_transfers.override_yes') }}</x-badge>
                        @else
                            <x-badge color="slate">{{ __('stock_transfers.override_no') }}</x-badge>
                        @endif
                    </x-table.td>
                </tr>
            @empty
                <tr wire:key="stock-transfer-empty">
                    <td colspan="10" class="px-4 py-8 text-center text-sm text-slate-500">
                        {{ __('stock_transfers.no_transfers') }}
                    </td>
                </tr>
            @endforelse
        </x-table>
        <div class="px-4 py-4">
            {{ $this->transfers->links() }}
        </div>
    </x-card>
</div>
