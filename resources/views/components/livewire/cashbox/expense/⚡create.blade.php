<?php

use App\Enums\ExpenseCategory;
use App\Enums\PaymentMethod;
use App\Enums\PaymentType;
use App\Models\Cashbox;
use App\Models\Expense;
use App\Models\Payment;
use App\Support\DocumentNumber;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component {
    public Cashbox $cashbox;

    public string $expenseCategory = '';

    public string $amount = '';

    public string $expenseDate = '';

    public string $description = '';

    public string $notes = '';

    public string $method = PaymentMethod::CASH->value;

    public function mount(Cashbox $cashbox): void
    {
        $this->cashbox = $cashbox;
        $this->expenseDate = today()->format('Y-m-d');
    }

    /**
     * @return array<string, string>
     */
    #[Computed]
    public function categoryOptions(): array
    {
        return collect(ExpenseCategory::cases())
            ->mapWithKeys(fn (ExpenseCategory $category): array => [$category->value => $category->label()])
            ->all();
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

    public function save(): void
    {
        if (! $this->cashbox->is_active) {
            $this->addError('cashbox', __('cashboxes.inactive'));

            return;
        }

        $this->validate([
            'expenseCategory' => ['required', Rule::enum(ExpenseCategory::class)],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'expenseDate' => ['required', 'date'],
            'description' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string'],
            'method' => ['required', Rule::enum(PaymentMethod::class)],
        ]);

        DB::transaction(function (): void {
            $expense = Expense::create([
                'document_number' => DocumentNumber::next('expense'),
                'expense_category' => $this->expenseCategory,
                'cashbox_id' => $this->cashbox->id,
                'amount' => (float) $this->amount,
                'expense_date' => $this->expenseDate,
                'description' => $this->description !== '' ? $this->description : null,
                'notes' => $this->notes !== '' ? $this->notes : null,
                'created_by' => Auth::id(),
            ]);

            Payment::create([
                'document_number' => DocumentNumber::next('payment'),
                'expense_id' => $expense->id,
                'cashbox_id' => $this->cashbox->id,
                'type' => PaymentType::payment,
                'method' => $this->method,
                'amount' => (float) $this->amount,
                'payment_date' => $this->expenseDate,
                'notes' => $this->notes !== '' ? $this->notes : null,
                'created_by' => Auth::id(),
            ]);
        });

        $this->redirectRoute('cashboxes.show', ['cashbox' => $this->cashbox], navigate: true);
    }
};
?>

<div class="mx-auto max-w-3xl space-y-6">
    <x-page-header :title="__('cashboxes.source_expense')" :subtitle="$cashbox->name">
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
                <x-form.select name="expenseCategory" wire:model="expenseCategory" :label="__('cashboxes.type')"
                    :options="$this->categoryOptions" :selected="$expenseCategory" />
                <x-form.input name="amount" type="number" step="0.01" min="0.01" wire:model="amount" :value="$amount"
                    :label="__('cashboxes.amount_out')" />
                <x-form.input name="expenseDate" type="date" wire:model="expenseDate" :value="$expenseDate"
                    :label="__('cashboxes.date')" />
                <x-form.select name="method" wire:model="method" :label="__('cashboxes.method')"
                    :options="$this->methodOptions" :selected="$method" />
                <x-form.input name="description" wire:model="description" :value="$description"
                    :label="__('cashboxes.description')" />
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
