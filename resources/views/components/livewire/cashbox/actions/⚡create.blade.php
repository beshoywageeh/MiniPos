<?php

use App\Models\Cashbox;
use Illuminate\Validation\Rule;
use Livewire\Component;

new class extends Component {
    public string $code = '';

    public string $name = '';

    public string $description = '';

    public string $openingBalance = '0';

    public bool $isActive = true;

    public function create(): void
    {
        $this->validate([
            'code' => ['required', 'string', 'max:30', Rule::unique('cashboxes', 'code')],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'openingBalance' => ['required', 'numeric', 'min:0'],
            'isActive' => ['boolean'],
        ]);

        Cashbox::create([
            'code' => $this->code,
            'name' => $this->name,
            'description' => filled($this->description) ? $this->description : null,
            'opening_balance' => (float) $this->openingBalance,
            'is_active' => $this->isActive,
        ]);

        $this->reset('code', 'name', 'description', 'openingBalance', 'isActive');
        $this->resetValidation();
        $this->dispatch('cashbox-created');
    }
};
?>

<div>
    <x-modal @cashbox-created.window="open = false">
        <x-slot:trigger>
            <x-button @click="open = true">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5"
                    stroke="currentColor" class="h-5 w-5">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                </svg>
                {{ __('cashboxes.add') }}
            </x-button>
        </x-slot:trigger>

        <x-slot:title>
            {{ __('cashboxes.add') }}
        </x-slot:title>

        <form class="space-y-4" wire:submit="create">
            <x-form.input name="code" wire:model="code" :label="__('cashboxes.code')" />
            <x-form.input name="name" wire:model="name" :label="__('cashboxes.name')" />
            <x-form.textarea name="description" wire:model="description" :label="__('cashboxes.description')" />
            <x-form.input name="openingBalance" type="number" step="0.01" min="0" wire:model="openingBalance"
                :label="__('cashboxes.opening_balance')" />
            <x-form.checkbox name="isActive" wire:model="isActive" :label="__('cashboxes.is_active')" :checked="$isActive" />

            <div class="flex justify-end gap-3 pt-2">
                <x-button variant="secondary" @click="open = false">
                    {{ __('general.cancel') }}
                </x-button>
                <x-button type="submit" wire:loading.attr="disabled">
                    {{ __('general.save') }}
                </x-button>
            </div>
        </form>
    </x-modal>
</div>
