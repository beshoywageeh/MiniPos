<?php

use App\Models\Cashbox;
use App\Support\CashboxLedger;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component {
    use WithPagination;

    #[Url]
    public string $search = '';

    /**
     * @return LengthAwarePaginator<int, Cashbox>
     */
    #[Computed]
    public function cashboxes(): LengthAwarePaginator
    {
        $ledger = app(CashboxLedger::class);
        $like = '%'.$ledger->escapeLike($this->search).'%';

        return $ledger->query()
            ->when($this->search !== '', function ($query) use ($like): void {
                $query->where(function ($query) use ($like): void {
                    $query
                        ->whereRaw('code LIKE ? ESCAPE CHAR(92)', [$like])
                        ->orWhereRaw('name LIKE ? ESCAPE CHAR(92)', [$like]);
                });
            })
            ->latest('id')
            ->paginate(10);
    }

    /**
     * @param  mixed  $value
     */
    public function updating(string $name, mixed $value): void
    {
        if ($name === 'search') {
            $this->resetPage();
        }
    }

    #[On('cashbox-created')]
    #[On('cashbox-updated')]
    #[On('cashbox-deleted')]
    public function refreshList(): void
    {
        //
    }

    public function toggleActive(int $cashboxId): void
    {
        $cashbox = Cashbox::findOrFail($cashboxId);

        $cashbox->update(['is_active' => ! $cashbox->is_active]);

        $this->dispatch('cashbox-updated');
    }
};
?>

<div class="mx-auto max-w-7xl space-y-6" x-data="{ flash: false, flashMessage: '' }"
    @cashbox-created.window="flashMessage = @js(__('cashboxes.created')); flash = true; setTimeout(() => flash = false, 3000)"
    @cashbox-updated.window="flashMessage = @js(__('cashboxes.updated')); flash = true; setTimeout(() => flash = false, 3000)"
    @cashbox-deleted.window="flashMessage = @js(__('cashboxes.deleted')); flash = true; setTimeout(() => flash = false, 3000)">
    <div x-show="flash" x-cloak x-transition.opacity
        class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-700">
        <span x-text="flashMessage"></span>
    </div>

    <x-page-header :title="__('cashboxes.title')" :subtitle="__('cashboxes.subtitle')">
        <x-slot:actions>
            <livewire:livewire.cashbox.actions.create />
        </x-slot:actions>
    </x-page-header>

    <x-card>
        <div class="border-b border-slate-200 px-5 py-4">
            <x-form.input name="search" wire:model.live.debounce.300ms="search" :label="__('general.search')" />
        </div>
        <x-table>
            @slot('head')
                <tr>
                    <x-table.th>#</x-table.th>
                    <x-table.th>{{ __('cashboxes.code') }}</x-table.th>
                    <x-table.th>{{ __('cashboxes.name') }}</x-table.th>
                    <x-table.th>{{ __('cashboxes.balance') }}</x-table.th>
                    <x-table.th>{{ __('cashboxes.status') }}</x-table.th>
                    <x-table.th>{{ __('general.created_at') }}</x-table.th>
                    <x-table.th>{{ __('general.actions') }}</x-table.th>
                </tr>
            @endslot
            @forelse ($this->cashboxes as $cashbox)
                <tr class="transition hover:bg-slate-50" wire:key="cashbox-{{ $cashbox->id }}">
                    <x-table.td class="text-slate-500">{{ $loop->index + 1 }}</x-table.td>
                    <x-table.td class="text-slate-500">{{ $cashbox->code }}</x-table.td>
                    <x-table.td class="font-medium text-slate-900">{{ $cashbox->name }}</x-table.td>
                    <x-table.td class="font-medium text-slate-900">
                        {{ number_format((float) $cashbox->opening_balance + (float) $cashbox->receipts_total - (float) $cashbox->payments_total, 2) }}
                    </x-table.td>
                    <x-table.td>
                        <x-badge :color="$cashbox->is_active ? 'emerald' : 'slate'">
                            {{ $cashbox->is_active ? __('cashboxes.active') : __('cashboxes.inactive') }}
                        </x-badge>
                    </x-table.td>
                    <x-table.td class="text-slate-500">{{ $cashbox->created_at->format('Y-m-d') }}</x-table.td>
                    <x-table.td>
                        <livewire:livewire.cashbox.actions.update :cashbox="$cashbox"
                            wire:key="cashbox-update-{{ $cashbox->id }}" />
                        <livewire:livewire.cashbox.actions.delete :cashbox="$cashbox"
                            wire:key="cashbox-delete-{{ $cashbox->id }}" />
                        <x-button variant="ghost" wire:click="toggleActive({{ $cashbox->id }})">
                            {{ $cashbox->is_active ? __('cashboxes.deactivate') : __('cashboxes.activate') }}
                        </x-button>
                        <x-button variant="ghost" :href="route('cashboxes.show', $cashbox)">
                            {{ __('cashboxes.view') }}
                        </x-button>
                    </x-table.td>
                </tr>
            @empty
                <tr>
                    <td colspan="7" class="px-4 py-8 text-center text-sm text-slate-500">
                        {{ __('cashboxes.no_records') }}
                    </td>
                </tr>
            @endforelse
        </x-table>
        <div class="px-4 py-4">
            {{ $this->cashboxes->links() }}
        </div>
    </x-card>
</div>
