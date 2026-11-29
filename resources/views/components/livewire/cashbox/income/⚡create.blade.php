<?php

use App\Enums\PaymentMethod;
use App\Enums\PaymentType;
use App\Models\Cashbox;
use App\Models\Party;
use App\Models\Payment;
use App\Support\DocumentNumber;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component {
    public Cashbox $cashbox;

    public string $amount = '';

    public string $paymentDate = '';

    public string $method = PaymentMethod::CASH->value;

    public int|string $partyId = '';

    public string $referenceNumber = '';

    public string $notes = '';

    public function mount(Cashbox $cashbox): void
    {
        $this->cashbox = $cashbox;
        $this->paymentDate = today()->format('Y-m-d');
    }

    /**
     * @return array<int|string, string>
     */
    #[Computed]
    public function partyOptions(): array
    {
        return Party::query()->orderBy('name')->pluck('name', 'id')->all();
    }

    /**
     * @return array<string, string>
     */
    #[Computed]
    public function methodOptions(): array
    {
        return collect(PaymentMethod::cases())
            ->mapWithKeys(fn (PaymentMethod $method): array => [$method->value => $method->label()])
            ->all();
    }

    /**
     * @param  mixed  $attributes
     * @return array<string, mixed>
     */
    protected function prepareForValidation(mixed $attributes): array
    {
        if (($attributes['partyId'] ?? null) === '') {
            $attributes['partyId'] = null;
        }

        return $attributes;
    }

    public function save(): void
    {
        if (! $this->cashbox->is_active) {
            $this->addError('cashbox', __('cashboxes.inactive'));

            return;
        }

        $this->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'paymentDate' => ['required', 'date'],
            'method' => ['required', Rule::enum(PaymentMethod::class)],
            'partyId' => ['nullable', 'integer', Rule::exists('parties', 'id')],
            'referenceNumber' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string'],
        ]);

        Payment::create([
            'document_number' => DocumentNumber::next('payment'),
            'party_id' => $this->partyId !== '' ? $this->partyId : null,
            'cashbox_id' => $this->cashbox->id,
            'type' => PaymentType::recipt,
            'method' => $this->method,
            'amount' => (float) $this->amount,
            'payment_date' => $this->paymentDate,
            'reference_number' => $this->referenceNumber !== '' ? $this->referenceNumber : null,
            'notes' => $this->notes !== '' ? $this->notes : null,
            'created_by' => Auth::id(),
        ]);

        $this->redirectRoute('cashboxes.show', ['cashbox' => $this->cashbox], navigate: true);
    }
};
?>

<div class="mx-auto max-w-3xl space-y-6">
    <x-page-header :title="__('cashboxes.source_income')" :subtitle="$cashbox->name">
        <x-slot:actions>
            <a href="{{ route('cashboxes.show', $cashbox) }}"
                class="inline-flex items-center rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">
                {{ __('cashboxes.back') }}
            </a>
        </x-slot:actions>
    </x-page-header>

    <form class="space-y-6" wire:submit="save">
        <x-card :title="__('cashboxes.details')">
            @error('cashbox')
                <p class="px-5 pt-4 text-sm text-rose-600">{{ $message }}</p>
            @enderror

            <div class="grid grid-cols-1 gap-4 p-5 sm:grid-cols-2">
                <x-form.input name="amount" type="number" step="0.01" min="0.01" wire:model="amount" :value="$amount"
                    :label="__('cashboxes.amount_in')" />
                <x-form.input name="paymentDate" type="date" wire:model="paymentDate" :value="$paymentDate"
                    :label="__('cashboxes.date')" />
                <x-form.select name="method" wire:model="method" :label="__('cashboxes.method')"
                    :options="$this->methodOptions" :selected="$method" />
                <x-form.select name="partyId" wire:model="partyId" :label="__('parties.name')"
                    :options="array_merge(['' => '—'], $this->partyOptions)" :selected="$partyId" />
                <x-form.input name="referenceNumber" wire:model="referenceNumber" :value="$referenceNumber"
                    :label="__('cashboxes.reference')" />
                <x-form.textarea name="notes" wire:model="notes" :value="$notes" :label="__('parties.note')" />
            </div>
        </x-card>

        <div class="flex justify-end gap-3">
            <a href="{{ route('cashboxes.show', $cashbox) }}"
                class="inline-flex items-center rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">
                {{ __('general.cancel') }}
            </a>
            <x-button type="submit" wire:loading.attr="disabled">
                {{ __('general.save') }}
            </x-button>
        </div>
    </form>
</div>
