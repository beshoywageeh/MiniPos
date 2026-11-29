<?php

use App\Enums\PaymentMethod;
use App\Enums\PaymentType;
use App\Models\Cashbox;
use App\Models\DocumentSequence;
use App\Models\Expense;
use App\Models\Party;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('guest is redirected from the income form', function () {
    $cashbox = Cashbox::factory()->create();
    expect(route('cashboxes.income.create', $cashbox))->toBe(url('/cashboxes/'.$cashbox->id.'/income'));

    $this->get(route('cashboxes.income.create', $cashbox))->assertRedirect(route('login'));
});

test('an inactive cashbox cannot receive income', function () {
    $cashbox = Cashbox::factory()->create(['is_active' => false]);

    Livewire::actingAs(User::factory()->create())
        ->test('livewire.cashbox.income.create', ['cashbox' => $cashbox])
        ->set('amount', 10)
        ->call('save')
        ->assertHasErrors(['cashbox']);

    expect(Payment::count())->toBe(0);
});

test('zero and negative amounts and invalid method are rejected without creating a payment', function () {
    $cashbox = Cashbox::factory()->create();
    $component = Livewire::actingAs(User::factory()->create())
        ->test('livewire.cashbox.income.create', ['cashbox' => $cashbox]);

    $component->set('amount', '0')->call('save')->assertHasErrors(['amount' => 'min']);
    $component->set('amount', '-1')->call('save')->assertHasErrors(['amount' => 'min']);
    $component->set('amount', 10)->set('method', 'bogus')->call('save')->assertHasErrors(['method']);

    expect(Payment::count())->toBe(0);
});

test('an unknown party is rejected', function () {
    $cashbox = Cashbox::factory()->create();

    Livewire::actingAs(User::factory()->create())
        ->test('livewire.cashbox.income.create', ['cashbox' => $cashbox])
        ->set('amount', 10)
        ->set('partyId', 999999)
        ->call('save')
        ->assertHasErrors(['partyId' => 'exists']);

    expect(Payment::count())->toBe(0);
});

test('income saves without a selected party', function () {
    DocumentSequence::factory()->forDocumentType('payment', 'PAY')->create();
    $cashbox = Cashbox::factory()->create();

    Livewire::actingAs(User::factory()->create())
        ->test('livewire.cashbox.income.create', ['cashbox' => $cashbox])
        ->set('amount', 10)
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('cashboxes.show', $cashbox));

    expect(Payment::count())->toBe(1)
        ->and(Payment::firstOrFail()->party_id)->toBeNull();
});

test('income creates one receipt payment with document number and redirects to the cashbox', function () {
    DocumentSequence::factory()->forDocumentType('payment', 'PAY')->create();
    $cashbox = Cashbox::factory()->create();
    $party = Party::factory()->create();
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test('livewire.cashbox.income.create', ['cashbox' => $cashbox])
        ->set('amount', 40)
        ->set('paymentDate', '2026-11-29')
        ->set('method', PaymentMethod::CASH)
        ->set('partyId', $party->id)
        ->set('referenceNumber', 'REF-1')
        ->set('notes', 'Counter cash')
        ->call('save')
        ->assertRedirect(route('cashboxes.show', $cashbox));

    $payment = Payment::firstOrFail();

    expect(Expense::count())->toBe(0);

    expect($payment->document_number)->toBe('PAY-000001')
        ->and($payment->type)->toBe(PaymentType::recipt)
        ->and($payment->sale_id)->toBeNull()
        ->and($payment->purchase_id)->toBeNull()
        ->and($payment->expense_id)->toBeNull()
        ->and((float) $payment->amount)->toBe(40.0)
        ->and($payment->cashbox_id)->toBe($cashbox->id)
        ->and($payment->method)->toBe(PaymentMethod::CASH)
        ->and($payment->party_id)->toBe($party->id)
        ->and($payment->reference_number)->toBe('REF-1')
        ->and($payment->notes)->toBe('Counter cash')
        ->and($payment->created_by)->toBe($user->id);
});
