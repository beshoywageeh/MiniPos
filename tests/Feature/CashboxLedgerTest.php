<?php

use App\Enums\PaymentType;
use App\Models\Cashbox;
use App\Models\Party;
use App\Models\Payment;
use App\Models\User;
use App\Support\CashboxLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('balance is opening balance plus receipts minus payments for that cashbox', function () {
    $ledger = app(CashboxLedger::class);
    $cashbox = Cashbox::factory()->create(['opening_balance' => 100]);
    $other = Cashbox::factory()->create(['opening_balance' => 50]);
    Payment::factory()->create(['cashbox_id' => $cashbox->id, 'type' => PaymentType::recipt, 'amount' => 40]);
    Payment::factory()->create(['cashbox_id' => $cashbox->id, 'type' => PaymentType::payment, 'amount' => 25]);
    Payment::factory()->create(['cashbox_id' => $other->id, 'type' => PaymentType::recipt, 'amount' => 999]);

    expect($ledger->balance($cashbox))->toBe(115.0);
});

test('total balance sums every cashbox using the same formula', function () {
    Cashbox::factory()->create(['opening_balance' => 100]);
    $second = Cashbox::factory()->create(['opening_balance' => 50]);
    Payment::factory()->create(['cashbox_id' => $second->id, 'type' => PaymentType::payment, 'amount' => 20]);

    expect(app(CashboxLedger::class)->totalBalance())->toBe(130.0);
});

test('soft deleting a cashbox does not remove its cash from the dashboard total', function () {
    $cashbox = Cashbox::factory()->create(['opening_balance' => 100]);
    Payment::factory()->create(['cashbox_id' => $cashbox->id, 'type' => PaymentType::recipt, 'amount' => 40]);
    Payment::factory()->create(['cashbox_id' => $cashbox->id, 'type' => PaymentType::payment, 'amount' => 25]);

    $cashbox->delete();

    $this->actingAs(User::factory()->create())
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee(number_format(115.00, 2));

    expect(app(CashboxLedger::class)->totalBalance())->toBe(115.0);
});

test('query exposes receipts_total and payments_total without one query per cashbox', function () {
    $cashboxes = Cashbox::factory()->count(2)->create(['opening_balance' => 100]);
    foreach ($cashboxes as $cashbox) {
        Payment::factory()->count(2)->create(['cashbox_id' => $cashbox->id, 'type' => PaymentType::recipt, 'amount' => 10]);
        Payment::factory()->create(['cashbox_id' => $cashbox->id, 'type' => PaymentType::payment, 'amount' => 5]);
    }

    DB::enableQueryLog();
    $rows = app(CashboxLedger::class)->query()->get();
    $queryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($rows)->toHaveCount(2)
        ->and((float) $rows->first()->receipts_total)->toBe(20.0)
        ->and((float) $rows->first()->payments_total)->toBe(5.0)
        ->and($queryCount)->toBeLessThanOrEqual(2);
});

test('entries filters by type search and date range and paginates at ten', function () {
    $cashbox = Cashbox::factory()->create();
    $party = Party::factory()->create(['name' => 'Unique Cafe']);
    Payment::factory()->count(10)->create([
        'cashbox_id' => $cashbox->id,
        'type' => PaymentType::recipt,
        'amount' => 1,
        'payment_date' => '2026-11-10 10:00:00',
    ]);
    Payment::factory()->create(['cashbox_id' => $cashbox->id, 'type' => PaymentType::recipt, 'amount' => 2, 'party_id' => $party->id, 'payment_date' => '2026-11-29 10:00:00', 'document_number' => 'PAY-HIT']);
    Payment::factory()->create(['cashbox_id' => $cashbox->id, 'type' => PaymentType::payment, 'amount' => 3, 'payment_date' => '2026-11-20 10:00:00']);
    $ledger = app(CashboxLedger::class);

    expect($ledger->entries($cashbox)->total())->toBe(12)
        ->and($ledger->entries($cashbox)->perPage())->toBe(10)
        ->and($ledger->entries($cashbox, ['type' => 'income'])->total())->toBe(11)
        ->and($ledger->entries($cashbox, ['type' => 'expense'])->total())->toBe(1)
        ->and($ledger->entries($cashbox, ['search' => 'Unique Cafe'])->total())->toBe(1)
        ->and($ledger->entries($cashbox, ['search' => 'PAY-HIT'])->total())->toBe(1)
        ->and($ledger->entries($cashbox, ['dateFrom' => '2026-11-29', 'dateTo' => '2026-11-29'])->total())->toBe(1);
});

test('ledger search treats like wildcards as literal characters', function (string $search, string $matching, string $other) {
    $cashbox = Cashbox::factory()->create();
    Payment::factory()->create(['cashbox_id' => $cashbox->id, 'document_number' => $matching]);
    Payment::factory()->create(['cashbox_id' => $cashbox->id, 'document_number' => $other]);

    $entries = app(CashboxLedger::class)->entries($cashbox, ['search' => $search]);

    expect($entries->total())->toBe(1)
        ->and($entries->first()->document_number)->toBe($matching);
})->with([
    'percent' => ['50%', 'PAY-50%', 'PAY-50X'],
    'underscore' => ['A_B', 'PAY-A_B', 'PAY-AXB'],
    'backslash' => ['A\\B', 'PAY-A\\B', 'PAY-AB'],
]);

test('running balance includes opening balance and counts each movement once', function () {
    $cashbox = Cashbox::factory()->create(['opening_balance' => 100]);
    $amounts = [10, -20, 30, -5];
    foreach ($amounts as $index => $amount) {
        Payment::factory()->create([
            'cashbox_id' => $cashbox->id,
            'type' => $amount > 0 ? PaymentType::recipt : PaymentType::payment,
            'amount' => abs($amount),
            'payment_date' => sprintf('2026-11-2%d 10:00:00', $index + 1),
        ]);
    }

    $balances = app(CashboxLedger::class)->entries($cashbox)->pluck('running_balance')->map(fn ($value) => (float) $value)->all();

    // entries() is newest-first; these are the balances in displayed order.
    expect($balances)->toBe([115.0, 120.0, 90.0, 110.0]);
});

test('running balance under a type filter matches the full payment timeline', function () {
    $cashbox = Cashbox::factory()->create(['opening_balance' => 100]);
    $amounts = [10, -20, 30, -5];
    foreach ($amounts as $index => $amount) {
        Payment::factory()->create([
            'cashbox_id' => $cashbox->id,
            'type' => $amount > 0 ? PaymentType::recipt : PaymentType::payment,
            'amount' => abs($amount),
            'payment_date' => sprintf('2026-11-2%d 10:00:00', $index + 1),
        ]);
    }

    $balances = app(CashboxLedger::class)->entries($cashbox, ['type' => 'income'])
        ->pluck('running_balance')
        ->map(fn ($value) => (float) $value)
        ->all();

    expect($balances)->toBe([120.0, 110.0]);
});

test('running balance under a date range matches the full payment timeline', function () {
    $cashbox = Cashbox::factory()->create(['opening_balance' => 100]);
    $amounts = [10, -20, 30, -5];
    foreach ($amounts as $index => $amount) {
        Payment::factory()->create([
            'cashbox_id' => $cashbox->id,
            'type' => $amount > 0 ? PaymentType::recipt : PaymentType::payment,
            'amount' => abs($amount),
            'payment_date' => sprintf('2026-11-2%d 10:00:00', $index + 1),
        ]);
    }

    $balances = app(CashboxLedger::class)->entries($cashbox, [
        'dateFrom' => '2026-11-23',
        'dateTo' => '2026-11-24',
    ])->pluck('running_balance')->map(fn ($value) => (float) $value)->all();

    expect($balances)->toBe([115.0, 120.0]);
});

test('source label distinguishes sale purchase expense and manual income', function () {
    $ledger = app(CashboxLedger::class);

    expect($ledger->sourceLabel(new Payment(['sale_id' => 1])))->toBe(__('cashboxes.source_sale'))
        ->and($ledger->sourceLabel(new Payment(['purchase_id' => 1])))->toBe(__('cashboxes.source_purchase'))
        ->and($ledger->sourceLabel(new Payment(['expense_id' => 1])))->toBe(__('cashboxes.source_expense'))
        ->and($ledger->sourceLabel(new Payment))->toBe(__('cashboxes.source_income'));
});

test('cashbox show renders details balance and a source-labelled ledger', function () {
    $cashbox = Cashbox::factory()->create(['code' => 'CASH-SHOW', 'name' => 'Main Safe', 'description' => '<script>alert("xss")</script>', 'opening_balance' => 100]);
    Payment::factory()->create(['cashbox_id' => $cashbox->id, 'type' => PaymentType::recipt, 'amount' => 40, 'document_number' => 'PAY-IN']);

    $component = Livewire::actingAs(User::factory()->create())
        ->test('livewire.cashbox.show', ['cashbox' => $cashbox])
        ->assertSee('CASH-SHOW')
        ->assertSee('Main Safe')
        ->assertSee(number_format(140.00, 2))
        ->assertSee('PAY-IN')
        ->assertSee(e($cashbox->description), false)
        ->assertDontSee($cashbox->description, false);

    expect($component->instance()->cashbox->id)->toBe($cashbox->id);
});

test('show filters are inclusive of date boundaries and split surviving rows over pages', function () {
    $cashbox = Cashbox::factory()->create();
    Payment::factory()->create([
        'cashbox_id' => $cashbox->id,
        'type' => PaymentType::recipt,
        'amount' => 10,
        'payment_date' => '2026-11-29 00:00:00',
        'document_number' => 'PAY-BOUNDARY',
    ]);
    foreach (range(1, 11) as $number) {
        Payment::factory()->create([
            'cashbox_id' => $cashbox->id,
            'type' => PaymentType::recipt,
            'amount' => 1,
            'payment_date' => sprintf('2026-11-29 %02d:00:00', $number + 9),
            'document_number' => sprintf('PAY-RECENT-%02d', $number),
        ]);
    }
    Payment::factory()->count(10)->create([
        'cashbox_id' => $cashbox->id,
        'payment_date' => '2026-11-01 10:00:00',
    ]);

    $component = Livewire::actingAs(User::factory()->create())
        ->test('livewire.cashbox.show', ['cashbox' => $cashbox])
        ->set('dateFrom', '2026-11-29')
        ->set('dateTo', '2026-11-29')
        ->assertSee('PAY-RECENT-11')
        ->assertDontSee('PAY-BOUNDARY')
        ->call('gotoPage', 2)
        ->assertSee('PAY-RECENT-01')
        ->assertSee('PAY-BOUNDARY')
        ->assertDontSee('PAY-RECENT-11');

    expect($component->instance()->entries()->total())->toBe(12)
        ->and($component->instance()->entries()->perPage())->toBe(10);
});

test('changing a ledger filter resets the ledger to the first page', function (array $changes) {
    $cashbox = Cashbox::factory()->create();
    $party = Party::factory()->create(['name' => 'Target Party']);
    Payment::factory()->create([
        'cashbox_id' => $cashbox->id,
        'party_id' => $party->id,
        'type' => PaymentType::payment,
        'amount' => 5,
        'payment_date' => '2026-11-01 10:00:00',
        'document_number' => 'PAY-TARGET',
    ]);
    foreach (range(1, 10) as $number) {
        Payment::factory()->create([
            'cashbox_id' => $cashbox->id,
            'type' => PaymentType::recipt,
            'amount' => 1,
            'payment_date' => '2026-11-10 10:00:00',
            'document_number' => sprintf('PAY-OTHER-%02d', $number),
        ]);
    }

    $component = Livewire::actingAs(User::factory()->create())
        ->test('livewire.cashbox.show', ['cashbox' => $cashbox])
        ->call('gotoPage', 2)
        ->assertSee('PAY-TARGET');

    foreach ($changes as $filter => $value) {
        $component->set($filter, $value);
    }

    $component->assertSee('PAY-TARGET')
        ->assertSet('paginators.page', 1);
})->with([
    'search' => [['search' => 'Target Party']],
    'type' => [['type' => 'expense']],
    'date range' => [['dateFrom' => '2026-11-01', 'dateTo' => '2026-11-01']],
]);

test('inactive cashbox history remains visible on the show page', function () {
    $cashbox = Cashbox::factory()->create(['is_active' => false]);
    Payment::factory()->create(['cashbox_id' => $cashbox->id, 'document_number' => 'PAY-OLD']);

    Livewire::actingAs(User::factory()->create())
        ->test('livewire.cashbox.show', ['cashbox' => $cashbox])
        ->assertSee(__('cashboxes.inactive'))
        ->assertSee('PAY-OLD');
});

test('show route requires auth and returns 404 for a missing id', function () {
    $cashbox = Cashbox::factory()->create();
    expect(route('cashboxes.show', $cashbox))->toBe(url('/cashboxes/'.$cashbox->id));

    $this->get(route('cashboxes.show', $cashbox))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->create())->get(route('cashboxes.show', 999999))->assertNotFound();
});

test('dashboard cash balance matches the ledger formula', function () {
    $cashbox = Cashbox::factory()->create(['opening_balance' => 100]);
    Payment::factory()->create(['cashbox_id' => $cashbox->id, 'type' => PaymentType::recipt, 'amount' => 40]);
    Payment::factory()->create(['cashbox_id' => $cashbox->id, 'type' => PaymentType::payment, 'amount' => 25]);

    $this->actingAs(User::factory()->create())
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee(number_format(115.00, 2));

    expect(app(CashboxLedger::class)->totalBalance())->toBe(115.0);
});
