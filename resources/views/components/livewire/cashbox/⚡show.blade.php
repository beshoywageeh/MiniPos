<?php

use App\Enums\PaymentType;
use App\Models\Cashbox;
use App\Models\Payment;
use App\Support\CashboxLedger;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component {
    use WithPagination;

    public Cashbox $cashbox;

    #[Url]
    public string $search = '';

    #[Url]
    public string $type = 'all';

    #[Url]
    public string $dateFrom = '';

    #[Url]
    public string $dateTo = '';

    public function mount(Cashbox $cashbox): void
    {
        $this->cashbox = $cashbox;
    }

    /**
     * @param  mixed  $value
     */
    public function updating(string $name, mixed $value): void
    {
        if (in_array($name, ['search', 'type', 'dateFrom', 'dateTo'], true)) {
            $this->resetPage();
        }
    }

    #[Computed]
    public function balance(): float
    {
        return app(CashboxLedger::class)->balance($this->cashbox);
    }

    /**
     * @return LengthAwarePaginator<int, Payment>
     */
    #[Computed]
    public function entries(): LengthAwarePaginator
    {
        return app(CashboxLedger::class)->entries($this->cashbox, [
            'search' => $this->search,
            'type' => $this->type,
            'dateFrom' => $this->dateFrom,
            'dateTo' => $this->dateTo,
        ]);
    }

    public function sourceLabel(Payment $payment): string
    {
        return app(CashboxLedger::class)->sourceLabel($payment);
    }
};
?>

<div class="mx-auto max-w-7xl space-y-6">
    <div class="flex items-center gap-2 text-sm text-slate-500">
        <a href="{{ route('cashboxes.index') }}" class="inline-flex items-center gap-1 hover:text-slate-700">
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5"
                stroke="currentColor" class="h-4 w-4">
                <path stroke-linecap="round" stroke-linejoin="round" d="M10.5 19.5 3 12m0 0 7.5-7.5M3 12h18" />
            </svg>
            {{ __('cashboxes.back') }}
        </a>
    </div>

    <x-page-header :title="$cashbox->name" :subtitle="$cashbox->code">
        <x-slot:actions>
            <x-badge :color="$cashbox->is_active ? 'emerald' : 'slate'">
                {{ $cashbox->is_active ? __('cashboxes.active') : __('cashboxes.inactive') }}
            </x-badge>
            <x-button variant="secondary" :href="route('cashboxes.income.create', $cashbox)">
                {{ __('cashboxes.source_income') }}
            </x-button>
            <x-button variant="secondary" :href="route('cashboxes.expense.create', $cashbox)">
                {{ __('cashboxes.source_expense') }}
            </x-button>
        </x-slot:actions>
    </x-page-header>

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <x-card :title="__('cashboxes.details')" class="lg:col-span-1">
            <dl class="divide-y divide-slate-100 text-sm">
                <div class="flex items-center justify-between px-5 py-3">
                    <dt class="text-slate-500">{{ __('cashboxes.code') }}</dt>
                    <dd class="font-medium text-slate-900">{{ $cashbox->code }}</dd>
                </div>
                <div class="flex items-center justify-between px-5 py-3">
                    <dt class="text-slate-500">{{ __('cashboxes.name') }}</dt>
                    <dd class="font-medium text-slate-900">{{ $cashbox->name }}</dd>
                </div>
                <div class="flex items-center justify-between px-5 py-3">
                    <dt class="text-slate-500">{{ __('cashboxes.description') }}</dt>
                    <dd class="font-medium text-slate-900">{{ $cashbox->description ?? '—' }}</dd>
                </div>
                <div class="flex items-center justify-between px-5 py-3">
                    <dt class="text-slate-500">{{ __('cashboxes.opening_balance') }}</dt>
                    <dd class="font-medium text-slate-900">{{ number_format((float) $cashbox->opening_balance, 2) }}</dd>
                </div>
                <div class="flex items-center justify-between px-5 py-3">
                    <dt class="text-slate-500">{{ __('cashboxes.balance') }}</dt>
                    <dd class="font-semibold text-slate-900">{{ number_format($this->balance, 2) }}</dd>
                </div>
                <div class="flex items-center justify-between px-5 py-3">
                    <dt class="text-slate-500">{{ __('cashboxes.status') }}</dt>
                    <dd>
                        <x-badge :color="$cashbox->is_active ? 'emerald' : 'slate'">
                            {{ $cashbox->is_active ? __('cashboxes.active') : __('cashboxes.inactive') }}
                        </x-badge>
                    </dd>
                </div>
            </dl>
        </x-card>

        <x-card :title="__('cashboxes.ledger')" class="lg:col-span-2">
            <div class="grid grid-cols-1 gap-4 border-b border-slate-200 px-5 py-4 sm:grid-cols-2 lg:grid-cols-4">
                <x-form.input name="search" wire:model.live.debounce.300ms="search" :value="$search"
                    :label="__('general.search')" />
                <x-form.select name="type" wire:model.live="type" :label="__('cashboxes.type')"
                    :options="['all' => __('cashboxes.all'), 'income' => __('cashboxes.income'), 'expense' => __('cashboxes.expense')]"
                    :selected="$type" />
                <x-form.input name="dateFrom" type="date" wire:model.live="dateFrom" :value="$dateFrom"
                    :label="__('cashboxes.date_from')" />
                <x-form.input name="dateTo" type="date" wire:model.live="dateTo" :value="$dateTo"
                    :label="__('cashboxes.date_to')" />
            </div>

            <x-table>
                @slot('head')
                    <tr>
                        <x-table.th>{{ __('cashboxes.date') }}</x-table.th>
                        <x-table.th>{{ __('cashboxes.document_number') }}</x-table.th>
                        <x-table.th>{{ __('cashboxes.source') }}</x-table.th>
                        <x-table.th>{{ __('cashboxes.reference') }}</x-table.th>
                        <x-table.th>{{ __('cashboxes.method') }}</x-table.th>
                        <x-table.th align="right">{{ __('cashboxes.amount_in') }}</x-table.th>
                        <x-table.th align="right">{{ __('cashboxes.amount_out') }}</x-table.th>
                        <x-table.th align="right">{{ __('cashboxes.running_balance') }}</x-table.th>
                    </tr>
                @endslot
                @forelse ($this->entries as $entry)
                    <tr class="transition hover:bg-slate-50" wire:key="cashbox-entry-{{ $entry->id }}">
                        <x-table.td class="text-slate-500">{{ $entry->payment_date?->format('Y-m-d') ?? '—' }}</x-table.td>
                        <x-table.td class="font-medium text-slate-900">{{ $entry->document_number }}</x-table.td>
                        <x-table.td class="text-slate-600">{{ $this->sourceLabel($entry) }}</x-table.td>
                        <x-table.td class="text-slate-600">
                            {{ $entry->party?->name ?? $entry->expense?->description ?? $entry->reference_number ?? '—' }}
                        </x-table.td>
                        <x-table.td class="text-slate-600">{{ $entry->method?->label() ?? '—' }}</x-table.td>
                        <x-table.td align="right" class="text-slate-600">
                            {{ $entry->type === PaymentType::recipt ? number_format((float) $entry->amount, 2) : '—' }}
                        </x-table.td>
                        <x-table.td align="right" class="text-slate-600">
                            {{ $entry->type === PaymentType::payment ? number_format((float) $entry->amount, 2) : '—' }}
                        </x-table.td>
                        <x-table.td align="right" class="font-semibold text-slate-900">
                            {{ number_format((float) $entry->running_balance, 2) }}
                        </x-table.td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="px-4 py-8 text-center text-sm text-slate-500">
                            {{ __('cashboxes.no_entries') }}
                        </td>
                    </tr>
                @endforelse
            </x-table>
            <div class="px-4 py-4">
                {{ $this->entries->links() }}
            </div>
        </x-card>
    </div>
</div>
