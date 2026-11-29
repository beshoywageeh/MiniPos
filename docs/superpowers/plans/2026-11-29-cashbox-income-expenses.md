# Cashbox Income and Expenses Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Build a cashbox area where admins manage cashboxes, post manual income and expenses, and see a trustworthy ledger and balance that includes sale receipts and purchase payments.

**Architecture:** `payments` is the single cash ledger; `expenses` holds detail rows, and every new expense writes a paired payment in one transaction. A `CashboxLedger` support class owns the balance/entry queries so index, detail, forms, and dashboard agree. Livewire 4 single-file components mirror the canonical `livewire.warehouse.*` screens.

**Tech Stack:** Laravel 13, PHP 8.5, Livewire 4 SFCs, Pest, SQLite, Tailwind shared Blade components.

**Spec:** `docs/superpowers/specs/2026-11-29-cashbox-income-expenses-design.md`

## Global Constraints

- Livewire 4 single-file components (`⚡` prefix) under `resources/views/components/livewire/cashbox/`, registered with `Route::livewire()`.
- Reuse the existing `cashboxes`, `expenses`, and `payments` tables, models, factories, enums, and document sequences. No new table.
- Use `DB::transaction()` when a user action writes more than one row; use `DocumentNumber::next()` for every document number.
- Keep form submit buttons inside the `<form>` body, never in a `<x-modal>` footer slot (`.ai/rules/views.md`).
- English copy in new `lang/en/cashboxes.php` and `lang/en/expenses.php`; enum labels use the existing `lang/en/PaymentType.php` and `lang/en/PaymentMethod.php`.
- Named routes and `route()` for all links.
- Pest feature tests with `User::factory()`, `Cashbox::factory()`, `Payment::factory()`, and `Expense::factory()`. TDD: failing tests first, then implementation, rerun the focused suite after each change.
- Run `vendor/bin/pint --dirty --format agent` after PHP changes and `pnpm run build` for frontend changes.
- The ledger is immutable after posting: no editing, voiding, or deleting payments/expenses.
- Do not block a transaction that would overdraw a cashbox.
- Balance formula: `opening_balance + SUM(receipt payments) − SUM(payment payments)` scoped to the cashbox.
- Artisan commands use `--no-interaction`; PHP uses curly braces, explicit return types, and constructor property promotion.

## Review Focus

These are the inputs the spec implies but its test list does not explicitly cover. Each is pinned to a task below.

1. A zero or negative amount posted as income or expense must be rejected (`min:0.01`) — Task 3 and Task 4 amount-validation tests.
2. A non-existent `party_id` on manual income must fail `exists:parties,id` rather than create a broken receipt — Task 3 invalid-party test.
3. A cashbox with payment or expense history must remain soft-deletable but must not be hard-deleted (`restrictOnDelete`) — Task 2 history-cashbox delete test.
4. `dateFrom`/`dateTo` filters must include entries on the boundary dates even though `payment_date` is a datetime — Task 5 inclusive-boundary test.
5. `running_balance` must include `opening_balance` and count a sale receipt, purchase payment, manual income, and expense payment each exactly once — Task 1 running-balance test.

---

### Task 1: Cashbox ledger support class

**Files:**
- Create: `app/Support/CashboxLedger.php`
- Create: `lang/en/cashboxes.php` (only the four `source_sale`, `source_purchase`, `source_expense`, `source_income` keys; Task 2 extends this same file)
- Test: `tests/Feature/CashboxLedgerTest.php`

**Interfaces:**
- Consumes: `App\Models\Cashbox`, `App\Models\Payment`, `App\Enums\PaymentType` (`recipt` → `'receipt'`, `payment` → `'payment'`), `Illuminate\Database\Eloquent\Builder`, `Illuminate\Pagination\LengthAwarePaginator`.
- Produces: `CashboxLedger::query(): Builder` (cashbox query with `withSum` aliases `receipts_total` and `payments_total`), `balance(Cashbox $cashbox): float`, `totalBalance(): float`, `entries(Cashbox $cashbox, array $filters = []): LengthAwarePaginator`, `sourceLabel(Payment $payment): string`.
- Filters shape: `array{search?: string, type?: string, dateFrom?: string, dateTo?: string}`; `type` values are `all`, `income`, `expense`.
- `entries()` returns 10 per page, newest first, with `party`, `expense`, `sale`, `purchase` eager loaded and a computed `running_balance` column.

- [ ] **Step 1: Write the failing ledger tests**

In `tests/Feature/CashboxLedgerTest.php` use `uses(RefreshDatabase::class)`. Create cashboxes with `opening_balance: 100`, then receipts and payments with `Payment::factory()->create(['cashbox_id' => ..., 'type' => PaymentType::recipt, 'amount' => ...])`. Write tests named and asserted as follows:

```php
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
    Payment::factory()->count(10)->create(['cashbox_id' => $cashbox->id, 'type' => PaymentType::recipt, 'amount' => 1]);
    Payment::factory()->create(['cashbox_id' => $cashbox->id, 'type' => PaymentType::recipt, 'amount' => 2, 'party_id' => $party->id, 'payment_date' => '2026-11-29 10:00:00', 'document_number' => 'PAY-HIT']);
    Payment::factory()->create(['cashbox_id' => $cashbox->id, 'type' => PaymentType::payment, 'amount' => 3, 'payment_date' => '2026-11-20 10:00:00']);
    $ledger = app(CashboxLedger::class);

    expect($ledger->entries($cashbox)->total())->toBe(12)
        ->and($ledger->entries($cashbox)->perPage())->toBe(10)
        ->and($ledger->entries($cashbox, ['type' => 'income'])->total())->toBe(11)
        ->and($ledger->entries($cashbox, ['type' => 'expense'])->total())->toBe(1)
        ->and($ledger->entries($cashbox, ['search' => 'Unique Cafe'])->total())->toBe(1)
        ->and($ledger->entries($cashbox, ['dateFrom' => '2026-11-29', 'dateTo' => '2026-11-29'])->total())->toBe(1);
});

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

test('source label distinguishes sale purchase expense and manual income', function () {
    $ledger = app(CashboxLedger::class);

    expect($ledger->sourceLabel(new Payment(['sale_id' => 1])))->toBe(__('cashboxes.source_sale'))
        ->and($ledger->sourceLabel(new Payment(['purchase_id' => 1])))->toBe(__('cashboxes.source_purchase'))
        ->and($ledger->sourceLabel(new Payment(['expense_id' => 1])))->toBe(__('cashboxes.source_expense'))
        ->and($ledger->sourceLabel(new Payment()))->toBe(__('cashboxes.source_income'));
});
```

Use `lang/en/cashboxes.php` keys `source_sale`, `source_purchase`, `source_expense`, `source_income` (created in this task; Task 2 only adds keys and must preserve these four).

- [ ] **Step 2: Run the tests to verify they fail**

Run: `vendor/bin/pest tests/Feature/CashboxLedgerTest.php --compact`
Expected: FAIL — `Class "App\Support\CashboxLedger" not found`.

- [ ] **Step 3: Implement `CashboxLedger`**

In `app/Support/CashboxLedger.php` implement the exact signatures from Interfaces. `query()` uses `withSum(['payments as receipts_total' => fn ($q) => $q->where('type', PaymentType::recipt)], 'amount')` and the matching `payments_total` for `PaymentType::payment`. `balance()` and `totalBalance()` use SQL `SUM()` aggregates, never `all()` in PHP. `entries()` builds the payment query with the four filters (`whereDate` for date bounds; search matches `document_number`, `reference_number`, party `name`, and expense `description`) and computes `running_balance` with a SQL window function: `SUM(CASE WHEN type = receipt THEN amount ELSE -amount END) OVER (ORDER BY payment_date, id ROWS UNBOUNDED PRECEDING) + opening_balance`. `sourceLabel()` reads `sale_id`, `purchase_id`, `expense_id`, then falls back to manual income.

- [ ] **Step 4: Run the tests to verify they pass**

Run: `vendor/bin/pest tests/Feature/CashboxLedgerTest.php --compact`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Support/CashboxLedger.php lang/en/cashboxes.php tests/Feature/CashboxLedgerTest.php
git commit -m "feat: add cashbox ledger balance and entry queries"
```

### Task 2: Cashbox routes, CRUD screens, language, and navigation

**Files:**
- Modify: `routes/web.php` (auth group, after warehouse routes)
- Create: `resources/views/components/livewire/cashbox/⚡index.blade.php`
- Create: `resources/views/components/livewire/cashbox/actions/⚡create.blade.php`
- Create: `resources/views/components/livewire/cashbox/actions/⚡update.blade.php`
- Create: `resources/views/components/livewire/cashbox/actions/⚡delete.blade.php`
- Extend: `lang/en/cashboxes.php` (created in Task 1 with the four `source_*` keys; preserve them)
- Modify: `lang/en/dashboard.php`, `resources/views/components/layout/sidebar.blade.php`
- Test: `tests/Feature/CashboxPagesTest.php`

**Interfaces:**
- Consumes: `CashboxLedger::query()` (Task 1); `Cashbox::factory()`.
- Produces: route names `cashboxes.index`, `cashboxes.show`, `cashboxes.income.create`, `cashboxes.expense.create`; component names `livewire.cashbox.index`, `livewire.cashbox.actions.create|update|delete`; events `cashbox-created`, `cashbox-updated`, `cashbox-deleted`.
- Public properties on create/update: `code`, `name`, `description`, `openingBalance`, `isActive`; actions `create()`, `update()`, `delete()`, `toggleActive(int $cashboxId)`.

- [ ] **Step 1: Write the failing page tests**

In `tests/Feature/CashboxPagesTest.php` use `uses(RefreshDatabase::class)`. Cover: guest redirect from index/show, index columns/search/empty state/pagination at 10, escaping of code and name (description escaping is covered on the show page in Task 5), create with duplicate-code and required-field errors and blank description stored as null, update with own code passing and another cashbox's code rejected, soft delete and activate/deactivate with `cashbox-updated`, sidebar link, and a cashbox with history remaining soft-deletable. The authenticated 404 assertion for `cashboxes.show` belongs to Task 5, which creates that component; this task's show-route test only checks the guest redirect.

```php
test('a cashbox with history can be soft deleted but not hard deleted', function () {
    $user = User::factory()->create();
    $cashbox = Cashbox::factory()->create();
    Payment::factory()->create(['cashbox_id' => $cashbox->id]);

    Livewire::actingAs($user)
        ->test('livewire.cashbox.actions.delete', ['cashbox' => $cashbox])
        ->call('delete')
        ->assertDispatched('cashbox-deleted');

    expect($cashbox->refresh()->trashed())->toBeTrue()
        ->and(Cashbox::withTrashed()->find($cashbox->id))->not->toBeNull();
});
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `vendor/bin/pest tests/Feature/CashboxPagesTest.php --compact`
Expected: FAIL — route `cashboxes.index` not defined.

- [ ] **Step 3: Add routes and language/navigation**

Add the four `Route::livewire()` routes from the spec's section A. Extend the existing `lang/en/cashboxes.php` from Task 1 with title, subtitle, field/button labels, status labels (`active` and `inactive`), flash messages, balance/ledger column labels, `no_records`, `no_entries`, and `delete_confirm`; keep its four existing `source_*` keys intact. Add `nav_cashboxes` to `lang/en/dashboard.php` and replace the placeholder `nav_expenses` sidebar entry (`href => '#'`) with the Cashboxes entry using `route('cashboxes.index')`, `request()->routeIs('cashboxes.*')`, and `wire:navigate`.

- [ ] **Step 4: Build the index and action components**

Mirror `livewire.warehouse.index` and its `actions/` components: `#[Url] search`, `WithPagination`, `#[Computed] cashboxes()` using `app(CashboxLedger::class)->query()`, 10 rows, `wire:key`, shared `x-table`/`x-badge`/`x-button`, and `#[On('cashbox-*')] refreshList()`. Display balance as `number_format((float) $cashbox->opening_balance + (float) $cashbox->receipts_total - (float) $cashbox->payments_total, 2)`. Validation: `code` required/string/max:30/`Rule::unique('cashboxes', 'code')` (ignore self on update), `name` required/string/max:255, `description` nullable string stored as `null` when blank, `openingBalance` required/numeric/min:0, `isActive` boolean. Submit buttons stay inside the `<form>`.

- [ ] **Step 5: Run the tests to verify they pass**

Run: `vendor/bin/pest tests/Feature/CashboxPagesTest.php --compact`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add routes/web.php lang/en/cashboxes.php lang/en/dashboard.php resources/views/components/layout/sidebar.blade.php resources/views/components/livewire/cashbox tests/Feature/CashboxPagesTest.php
git commit -m "feat: add cashbox management screens"
```

### Task 3: Manual income entry

**Files:**
- Create: `resources/views/components/livewire/cashbox/income/⚡create.blade.php`
- Test: `tests/Feature/CashboxIncomeTest.php`

**Interfaces:**
- Consumes: `cashboxes.income.create` route and `Cashbox` model from Task 2; `DocumentNumber::next('payment')`; `PaymentType::recipt`; `PaymentMethod`.
- Produces: component `livewire.cashbox.income.create` with `mount(Cashbox $cashbox): void`, public properties `amount`, `paymentDate`, `method`, `partyId`, `referenceNumber`, `notes`, and `save(): void` that redirects to `cashboxes.show`.

- [ ] **Step 1: Write the failing income tests**

```php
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
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `vendor/bin/pest tests/Feature/CashboxIncomeTest.php --compact`
Expected: FAIL — component not found.

- [ ] **Step 3: Implement the income component**

`mount()` only stores the cashbox (so an inactive cashbox's form can render); `save()` validates `$this->cashbox->is_active` and adds an error on `cashbox` when it is inactive. Validation: `amount` required/numeric/min:0.01, `paymentDate` required/date (default `today()`), `method` required/`Rule::enum(PaymentMethod::class)` default `cash`, `partyId` nullable/`exists:parties,id`, `referenceNumber` nullable/string/max:100, `notes` nullable/string. Create one `Payment` with the exact values asserted in the test and redirect via `redirectRoute('cashboxes.show', ['cashbox' => $this->cashbox], navigate: true)`.

- [ ] **Step 4: Run the tests to verify they pass**

Run: `vendor/bin/pest tests/Feature/CashboxIncomeTest.php --compact`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add resources/views/components/livewire/cashbox/income tests/Feature/CashboxIncomeTest.php
git commit -m "feat: add manual cashbox income entry"
```

### Task 4: Expense entry with paired payment

**Files:**
- Create: `resources/views/components/livewire/cashbox/expense/⚡create.blade.php`
- Create: `lang/en/expenses.php`
- Test: `tests/Feature/CashboxExpenseTest.php`

**Interfaces:**
- Consumes: `cashboxes.expense.create` route and `Cashbox` model; `ExpenseCategory`, `PaymentMethod`, `DocumentNumber::next('expense'|'payment')`.
- Produces: component `livewire.cashbox.expense.create` with `mount(Cashbox $cashbox): void`, public properties `expenseCategory`, `amount`, `expenseDate`, `description`, `notes`, `method`, and `save(): void`.
- `lang/en/expenses.php` keys: `office`, `travel`, `entertainment`, `utilities`, `salaries`, `rent`, `maintenance`, `insurance`, `taxes`, `advertising`.

- [ ] **Step 1: Write the failing expense tests**

Import `RuntimeException` in the test file for the rollback test.

```php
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
        ->and($payment->document_number)->toBe('PAY-000001')
        ->and($payment->expense_id)->toBe($expense->id)
        ->and($payment->type)->toBe(PaymentType::payment)
        ->and((float) $payment->amount)->toBe(50.0)
        ->and($payment->payment_date->toDateString())->toBe($expense->expense_date->toDateString())
        ->and($payment->cashbox_id)->toBe($cashbox->id)
        ->and($payment->created_by)->toBe($user->id);
});

test('a failure after the expense insert leaves neither row', function () {
    DocumentSequence::factory()->forDocumentType('expense', 'EXP')->create();
    $cashbox = Cashbox::factory()->create();

    expect(fn () => Livewire::actingAs(User::factory()->create())
        ->test('livewire.cashbox.expense.create', ['cashbox' => $cashbox])
        ->set('expenseCategory', ExpenseCategory::RENT)
        ->set('amount', 50)
        ->call('save'))->toThrow(RuntimeException::class);

    expect(Expense::count())->toBe(0)->and(Payment::count())->toBe(0);
});
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `vendor/bin/pest tests/Feature/CashboxExpenseTest.php --compact`
Expected: FAIL — component not found.

- [ ] **Step 3: Implement the expense component**

Validate before any insert: `expenseCategory` required/`Rule::enum(ExpenseCategory::class)`, `amount` required/numeric/min:0.01, `expenseDate` required/date (default `today()`), `description` nullable/string/max:255, `notes` nullable/string, `method` required/`Rule::enum(PaymentMethod::class)` default `cash`; inactive cashbox adds an error on `cashbox`. Inside one `DB::transaction()` create the `Expense` then the paired `Payment` using `DocumentNumber::next('expense')` and `DocumentNumber::next('payment')`, `expense_id`, `type = PaymentType::payment`, the same amount, `payment_date = expense_date`, and `created_by = Auth::id()`. Redirect via `redirectRoute('cashboxes.show', ['cashbox' => $this->cashbox], navigate: true)`. Use `x-form.select` with `ExpenseCategory::cases()`/`PaymentMethod::cases()` mapped to labels.

- [ ] **Step 4: Run the tests to verify they pass**

Run: `vendor/bin/pest tests/Feature/CashboxExpenseTest.php --compact`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add resources/views/components/livewire/cashbox/expense lang/en/expenses.php tests/Feature/CashboxExpenseTest.php
git commit -m "feat: add paired cashbox expense entry"
```

### Task 5: Cashbox detail page and ledger table

**Files:**
- Create: `resources/views/components/livewire/cashbox/⚡show.blade.php`
- Modify: `tests/Feature/CashboxLedgerTest.php`

**Interfaces:**
- Consumes: `CashboxLedger::balance()`, `entries()`, `sourceLabel()` (Task 1); route names from Task 2.
- Produces: component `livewire.cashbox.show` with `mount(Cashbox $cashbox): void`, `#[Url]` properties `search`, `type`, `dateFrom`, `dateTo`, and a `#[Computed] entries()` passthrough.

- [ ] **Step 1: Write the failing show-page tests**

Append to `tests/Feature/CashboxLedgerTest.php`:

```php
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

test('show filters are inclusive of date boundaries and paginate at ten', function () {
    $cashbox = Cashbox::factory()->create();
    Payment::factory()->create([
        'cashbox_id' => $cashbox->id,
        'type' => PaymentType::recipt,
        'amount' => 10,
        'payment_date' => '2026-11-29 23:59:00',
        'document_number' => 'PAY-BOUNDARY',
    ]);
    Payment::factory()->count(10)->create(['cashbox_id' => $cashbox->id]);

    $component = Livewire::actingAs(User::factory()->create())
        ->test('livewire.cashbox.show', ['cashbox' => $cashbox])
        ->set('dateFrom', '2026-11-29')
        ->set('dateTo', '2026-11-29')
        ->assertSee('PAY-BOUNDARY');

    expect($component->instance()->entries()->total())->toBe(1)
        ->and($component->instance()->entries()->perPage())->toBe(10);
});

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
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `vendor/bin/pest tests/Feature/CashboxLedgerTest.php --compact`
Expected: FAIL — component not found.

- [ ] **Step 3: Build the show component**

Mirror `livewire.warehouse.show`: back link, `x-page-header`, details `x-card`, and a ledger `x-table` with columns date, document number, source label, description/reference, method, amount in, amount out, running balance. `#[Url] public string $search`, `$type = 'all'`, `$dateFrom = ''`, `$dateTo = ''`; bind with `wire:model.live.debounce.300ms` for search and `wire:model.live` for selects/dates. `#[Computed] entries()` returns `app(CashboxLedger::class)->entries($this->cashbox, [...])`. Buttons link to `cashboxes.income.create` and `cashboxes.expense.create`; show `cashboxes.no_entries` when empty and `$this->entries->links()`.

- [ ] **Step 4: Run the tests to verify they pass**

Run: `vendor/bin/pest tests/Feature/CashboxLedgerTest.php --compact`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add resources/views/components/livewire/cashbox/⚡show.blade.php tests/Feature/CashboxLedgerTest.php
git commit -m "feat: add cashbox detail and ledger view"
```

### Task 6: Dashboard balance and final verification

**Files:**
- Modify: `routes/web.php` (dashboard closure, line with `Cashbox::query()->sum('opening_balance')`)
- Modify: `tests/Feature/CashboxLedgerTest.php`
- Remove now-unused `use App\Models\Cashbox;` import if the dashboard closure no longer uses it.

**Interfaces:**
- Consumes: `CashboxLedger::totalBalance()` (Task 1).

- [ ] **Step 1: Write the failing dashboard test**

Append to `tests/Feature/CashboxLedgerTest.php`:

```php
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
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `vendor/bin/pest tests/Feature/CashboxLedgerTest.php --filter='dashboard cash balance' --compact`
Expected: FAIL — dashboard still shows 100.00.

- [ ] **Step 3: Use the ledger for the dashboard card**

Replace `$cashBalance = Cashbox::query()->sum('opening_balance');` with `$cashBalance = app(CashboxLedger::class)->totalBalance();` and add the `use App\Support\CashboxLedger;` import.

- [ ] **Step 4: Run the test to verify it passes**

Run: `vendor/bin/pest tests/Feature/CashboxLedgerTest.php --filter='dashboard cash balance' --compact`
Expected: PASS.

- [ ] **Step 5: Verify the whole feature**

Run each command separately and require all to pass:

```bash
vendor/bin/pest tests/Feature/CashboxPagesTest.php tests/Feature/CashboxIncomeTest.php tests/Feature/CashboxExpenseTest.php tests/Feature/CashboxLedgerTest.php --compact
vendor/bin/pest --compact
vendor/bin/pint --dirty --format agent
pnpm run build
```

- [ ] **Step 6: Commit**

```bash
git add routes/web.php tests/Feature/CashboxLedgerTest.php public/vite
git commit -m "feat: align dashboard cash balance with ledger"
```

Only stage `public/vite` if `pnpm run build` changed tracked manifest files; check `git status` first.
