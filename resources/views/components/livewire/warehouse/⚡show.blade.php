<?php

use App\Models\Warehouse;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component {
    use WithPagination;

    public Warehouse $warehouse;

    public function mount(Warehouse $warehouse): void
    {
        $this->warehouse = $warehouse;
    }

    #[Computed]
    public function salesCount(): int
    {
        return $this->warehouse->sales()->count();
    }

    #[Computed]
    public function salesTotal(): float
    {
        return (float) $this->warehouse->sales()->sum('total_amount');
    }

    #[Computed]
    public function sales()
    {
        return $this->warehouse->sales()
            ->with('party')
            ->latest('invoice_date')
            ->latest('id')
            ->paginate(10);
    }
};
?>

<div class="mx-auto max-w-7xl space-y-6">
    <div class="flex items-center gap-2 text-sm text-slate-500">
        <a href="{{ route('warehouses.index') }}" class="inline-flex items-center gap-1 hover:text-slate-700">
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5"
                stroke="currentColor" class="h-4 w-4">
                <path stroke-linecap="round" stroke-linejoin="round" d="M10.5 19.5 3 12m0 0 7.5-7.5M3 12h18" />
            </svg>
            {{ __('warehouses.back') }}
        </a>
    </div>

    <x-page-header :title="$warehouse->name" :subtitle="$warehouse->code">
        <x-slot:actions>
            <x-badge :color="$warehouse->is_active ? 'emerald' : 'slate'">
                {{ $warehouse->is_active ? __('warehouses.active') : __('warehouses.inactive') }}
            </x-badge>
        </x-slot:actions>
    </x-page-header>

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <x-card :title="__('warehouses.details')" class="lg:col-span-1">
            <dl class="divide-y divide-slate-100 text-sm">
                <div class="flex items-center justify-between px-5 py-3">
                    <dt class="text-slate-500">{{ __('warehouses.code') }}</dt>
                    <dd class="font-medium text-slate-900">{{ $warehouse->code }}</dd>
                </div>
                <div class="flex items-center justify-between px-5 py-3">
                    <dt class="text-slate-500">{{ __('warehouses.name') }}</dt>
                    <dd class="font-medium text-slate-900">{{ $warehouse->name }}</dd>
                </div>
                <div class="flex items-center justify-between px-5 py-3">
                    <dt class="text-slate-500">{{ __('warehouses.address') }}</dt>
                    <dd class="font-medium text-slate-900">{{ $warehouse->address ?? '—' }}</dd>
                </div>
                <div class="flex items-center justify-between px-5 py-3">
                    <dt class="text-slate-500">{{ __('warehouses.note') }}</dt>
                    <dd class="font-medium text-slate-900">{{ $warehouse->note ?? '—' }}</dd>
                </div>
                <div class="flex items-center justify-between px-5 py-3">
                    <dt class="text-slate-500">{{ __('warehouses.status') }}</dt>
                    <dd>
                        <x-badge :color="$warehouse->is_active ? 'emerald' : 'slate'">
                            {{ $warehouse->is_active ? __('warehouses.active') : __('warehouses.inactive') }}
                        </x-badge>
                    </dd>
                </div>
            </dl>
        </x-card>

        <x-card :title="__('warehouses.sales')" class="lg:col-span-2">
            <div class="grid grid-cols-1 divide-y divide-slate-100 border-b border-slate-100 sm:grid-cols-2 sm:divide-x sm:divide-y-0">
                <div class="px-5 py-4">
                    <p class="text-sm text-slate-500">{{ __('warehouses.sales_count') }}</p>
                    <p class="mt-1 text-lg font-semibold text-slate-900">{{ number_format($this->salesCount) }}</p>
                </div>
                <div class="px-5 py-4">
                    <p class="text-sm text-slate-500">{{ __('warehouses.sales_total') }}</p>
                    <p class="mt-1 text-lg font-semibold text-slate-900">{{ number_format($this->salesTotal, 2) }}</p>
                </div>
            </div>

            <x-table>
                @slot('head')
                    <tr>
                        <x-table.th>{{ __('warehouses.document_number') }}</x-table.th>
                        <x-table.th>{{ __('warehouses.invoice_date') }}</x-table.th>
                        <x-table.th>{{ __('warehouses.customer') }}</x-table.th>
                        <x-table.th align="right">{{ __('warehouses.total') }}</x-table.th>
                        <x-table.th>{{ __('warehouses.status') }}</x-table.th>
                        <x-table.th>{{ __('warehouses.invoice') }}</x-table.th>
                    </tr>
                @endslot
                @forelse ($this->sales as $sale)
                    @php
                        $statusColors = [
                            'paid' => 'emerald',
                            'partial' => 'amber',
                            'pending' => 'sky',
                            'approved' => 'indigo',
                            'draft' => 'slate',
                        ];
                    @endphp
                    <tr class="transition hover:bg-slate-50" wire:key="warehouse-sale-{{ $sale->id }}">
                        <x-table.td class="font-medium text-slate-900">{{ $sale->document_number }}</x-table.td>
                        <x-table.td class="text-slate-500">{{ $sale->invoice_date->format('Y-m-d') }}</x-table.td>
                        <x-table.td class="text-slate-600">{{ $sale->party?->name ?? __('sales.no_customer') }}</x-table.td>
                        <x-table.td align="right" class="font-semibold text-slate-900">{{ number_format((float) $sale->total_amount, 2) }}</x-table.td>
                        <x-table.td>
                            <x-badge :color="$statusColors[$sale->status->value] ?? 'slate'">
                                {{ $sale->status->label() }}
                            </x-badge>
                        </x-table.td>
                        <x-table.td>
                            <a href="{{ route('sales.invoice_preview', $sale) }}" class="text-indigo-600 hover:text-indigo-800 hover:underline">
                                {{ __('warehouses.invoice') }}
                            </a>
                        </x-table.td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="px-4 py-8 text-center text-sm text-slate-500">
                            {{ __('warehouses.no_sales') }}
                        </td>
                    </tr>
                @endforelse
            </x-table>
            <div class="px-4 py-4">
                {{ $this->sales->links() }}
            </div>
        </x-card>
    </div>
</div>
