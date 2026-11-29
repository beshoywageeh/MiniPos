<?php

use App\Enums\ExpenseCategory;
use App\Enums\PaymentMethod;
use App\Enums\PaymentType;
use App\Models\Cashbox;
use App\Models\DocumentSequence;
use App\Models\Expense;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use RuntimeException as GlobalRuntimeException;

uses(RefreshDatabase::class);

test('guest is redirected from the expense form', function () {
    $cashbox = Cashbox::factory()->create();
    expect(route('cashboxes.expense.create', $cashbox))->toBe(url('/cashboxes/'.$cashbox->id.'/expenses'));

    $this->get(route('cashboxes.expense.create', $cashbox))->assertRedirect(route('login'));
});

test('an inactive cashbox cannot receive an expense', function () {
    $cashbox = Cashbox::factory()->create(['is_active' => false]);

    Livewire::actingAs(User::factory()->create())
        ->test('livewire.cashbox.expense.create', ['cashbox' => $cashbox])
        ->set('expenseCategory', ExpenseCategory::OFFICE)
        ->set('amount', 50)
        ->call('save')
        ->assertHasErrors(['cashbox']);

    expect(Expense::count())->toBe(0)->and(Payment::count())->toBe(0);
});

test('invalid category or non-positive amount creates no expense and no payment', function () {
    DocumentSequence::factory()->forDocumentType('expense', 'EXP')->create();
    DocumentSequence::factory()->forDocumentType('payment', 'PAY')->create();
    $cashbox = Cashbox::factory()->create();
    $component = Livewire::actingAs(User::factory()->create())
        ->test('livewire.cashbox.expense.create', ['cashbox' => $cashbox]);

    $component->set('expenseCategory', 'bogus')->set('amount', 50)->call('save')->assertHasErrors(['expenseCategory']);
    $component->set('expenseCategory', ExpenseCategory::OFFICE)->set('amount', '0')->call('save')->assertHasErrors(['amount' => 'min']);

    expect(Expense::count())->toBe(0)->and(Payment::count())->toBe(0);
});

test('expense creates paired expense and payment rows and redirects to the cashbox', function () {
    DocumentSequence::factory()->forDocumentType('expense', 'EXP')->create();
    DocumentSequence::factory()->forDocumentType('payment', 'PAY')->create();
    $cashbox = Cashbox::factory()->create();
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test('livewire.cashbox.expense.create', ['cashbox' => $cashbox])
        ->set('expenseCategory', ExpenseCategory::OFFICE)
        ->set('amount', 50)
        ->set('expenseDate', '2026-11-29')
        ->set('description', 'Stationery')
        ->set('notes', 'Monthly supply')
        ->set('method', PaymentMethod::BANK_TRANSFER)
        ->call('save')
        ->assertRedirect(route('cashboxes.show', $cashbox));

    $expense = Expense::firstOrFail();
    $payment = Payment::firstOrFail();

    expect($expense->document_number)->toBe('EXP-000001')
        ->and($expense->expense_category)->toBe(ExpenseCategory::OFFICE)
        ->and((float) $expense->amount)->toBe(50.0)
        ->and($expense->expense_date->toDateString())->toBe('2026-11-29')
        ->and($expense->description)->toBe('Stationery')
        ->and($expense->notes)->toBe('Monthly supply')
        ->and($expense->cashbox_id)->toBe($cashbox->id)
        ->and($expense->created_by)->toBe($user->id);

    expect($payment->document_number)->toBe('PAY-000001')
        ->and($payment->expense_id)->toBe($expense->id)
        ->and($payment->type)->toBe(PaymentType::payment)
        ->and((float) $payment->amount)->toBe(50.0)
        ->and($payment->payment_date->toDateString())->toBe($expense->expense_date->toDateString())
        ->and($payment->cashbox_id)->toBe($cashbox->id)
        ->and($payment->method)->toBe(PaymentMethod::BANK_TRANSFER)
        ->and($payment->notes)->toBe('Monthly supply')
        ->and($payment->created_by)->toBe($user->id);
});

test('a failure after the expense insert leaves neither row', function () {
    DocumentSequence::factory()->forDocumentType('expense', 'EXP')->create();
    $cashbox = Cashbox::factory()->create();

    expect(fn () => Livewire::actingAs(User::factory()->create())
        ->test('livewire.cashbox.expense.create', ['cashbox' => $cashbox])
        ->set('expenseCategory', ExpenseCategory::RENT)
        ->set('amount', 50)
        ->call('save'))->toThrow(GlobalRuntimeException::class);

    expect(Expense::count())->toBe(0)->and(Payment::count())->toBe(0);
});
