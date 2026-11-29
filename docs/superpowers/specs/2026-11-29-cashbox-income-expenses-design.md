# Cashbox Income and Expenses — Design

- **Date:** 2026-11-29
- **Status:** Approved design, pending spec review
- **Scope owner:** MiniPOS admin area

## Objective

Give the shop admin the first usable Cashbox area:

1. Create, edit, deactivate, and soft-delete cashboxes.
2. Record manual income (money in that is not a sale).
3. Record expenses (money out that is not a purchase).
4. Open a cashbox to see a filtered ledger of all money in and out, including receipts and payments already created by sales and purchases, with a computed current balance.

## Non-goals

- Editing, voiding, reversing, or deleting posted payments/expenses (the ledger is immutable after posting).
- Transfers between cashboxes, cash counts, or reconciliation workflows.
- Multi-currency support.
- Blocking a transaction that would overdraw a cashbox (no such constraint exists today and current sale/purchase recording does not enforce one).
- CSV/report exports or the Phase 2B stock reports work.
- Filling in the empty `CashboxController` / `ExpenseController` resource scaffolds.

## Conventions

- Livewire 4 single-file components (`⚡` prefix) under `resources/views/components/livewire/cashbox/`, registered with `Route::livewire()`, matching the canonical `livewire.warehouse.*` pattern.
- Reuse the existing `cashboxes`, `expenses`, and `payments` tables, models, factories, enums, and document sequences. No new table.
- Use `DB::transaction()` when a user action writes more than one row; use `DocumentNumber::next()` for every document number.
- Keep form submit buttons inside the `<form>` body, never in a `<x-modal>` footer slot (`.ai/rules/views.md`).
- English copy in new `lang/en/cashboxes.php` and `lang/en/expenses.php`; enum labels use the existing `lang/en/PaymentType.php` and `lang/en/PaymentMethod.php`.
- Named routes and `route()` for all links.
- Pest feature tests with `User::factory()`, `Cashbox::factory()`, `Payment::factory()`, and `Expense::factory()`. TDD: failing tests first, then implementation, rerun the focused suite after each change.
- Run `vendor/bin/pint --dirty --format agent` after PHP changes and `pnpm run build` for frontend changes.

## A. Routes and component layout

Add these routes inside the existing `auth` group in `routes/web.php`, near the warehouse routes:

```php
Route::livewire('/cashboxes', 'livewire.cashbox.index')->name('cashboxes.index');
Route::livewire('/cashboxes/{cashbox}', 'livewire.cashbox.show')
    ->whereNumber('cashbox')
    ->name('cashboxes.show');
Route::livewire('/cashboxes/{cashbox}/income', 'livewire.cashbox.income.create')
    ->whereNumber('cashbox')
    ->name('cashboxes.income.create');
Route::livewire('/cashboxes/{cashbox}/expenses', 'livewire.cashbox.expense.create')
    ->whereNumber('cashbox')
    ->name('cashboxes.expense.create');
```

New components:

- `resources/views/components/livewire/cashbox/⚡index.blade.php`
- `resources/views/components/livewire/cashbox/actions/⚡create.blade.php`
- `resources/views/components/livewire/cashbox/actions/⚡update.blade.php`
- `resources/views/components/livewire/cashbox/actions/⚡delete.blade.php`
- `resources/views/components/livewire/cashbox/⚡show.blade.php`
- `resources/views/components/livewire/cashbox/income/⚡create.blade.php`
- `resources/views/components/livewire/cashbox/expense/⚡create.blade.php`

New support class:

- `app/Support/CashboxLedger.php` — owns the balance aggregate and filtered ledger query so index/show/forms share one definition.

New language and test files:

- `lang/en/cashboxes.php`, `lang/en/expenses.php`
- `tests/Feature/CashboxPagesTest.php`, `tests/Feature/CashboxIncomeTest.php`, `tests/Feature/CashboxExpenseTest.php`, `tests/Feature/CashboxLedgerTest.php`

## B. Ledger model and balance rules

`payments` is the single source of truth for cash movement. `expenses` is the detail record for money out; each expense has exactly one paired payment, as `DemoDataSeeder::seedExpense()` already does (`database/seeders/DemoDataSeeder.php:399-420`).

- **Balance** for a cashbox = `opening_balance + SUM(payments where type = receipt) − SUM(payments where type = payment)`, scoped to that `cashbox_id`. Sale receipts, purchase payments, manual income, and expense payments all participate.
- **Income** creates exactly one `Payment`: `type = receipt`, `sale_id`/`purchase_id`/`expense_id` null, optional `party_id`, `cashbox_id`, `method`, `amount`, `payment_date`, `reference_number`, `notes`, `document_number = DocumentNumber::next('payment')`, `created_by = Auth::id()`.
- **Expense** creates two rows in one `DB::transaction()`:
  1. `Expense`: `document_number = DocumentNumber::next('expense')`, `expense_category`, `cashbox_id`, `amount`, `expense_date`, `description`, `notes`, `created_by`.
  2. `Payment`: `document_number = DocumentNumber::next('payment')`, `cashbox_id`, `expense_id`, `type = payment`, `method`, `amount` (same as expense), `payment_date = expense_date`, `created_by`. No `party_id`.
- **Source labels** in the ledger are derived from the payment: `sale_id` → sale receipt, `purchase_id` → purchase payment, `expense_id` → expense (category/description), all three null → manual income.
- `CashboxLedger` uses SQL `SUM()` aggregates and a single query builder for entries; the index must not run one query per cashbox.
- Existing foreign keys use `restrictOnDelete()` on `payments.cashbox_id` and `expenses.cashbox_id`, so a cashbox with history cannot be force-deleted; soft delete remains available.
- The dashboard card currently sums only `cashboxes.opening_balance` (`routes/web.php:70`). Update it to use the same ledger formula so it agrees with the new screens, and cover that in tests.

## C. Cashbox CRUD (`livewire.cashbox.index` and nested actions)

The index mirrors `livewire.warehouse.index`: `WithPagination`, `#[Url]` search, 10 rows per page, `wire:key` on rows, `x-table` markup, shared `x-badge`/`x-button` components, and a `#[On('cashbox-*')]` refresh action. Columns: code, name, computed balance, status badge, created date, and actions.

| Field | Rules / behavior |
| --- | --- |
| `code` | Required, string, max 30, unique on `cashboxes.code` (ignore self on update). |
| `name` | Required, string, max 255. |
| `description` | Nullable string; store `null` when blank. |
| `openingBalance` | Required numeric, min 0. |
| `isActive` | Boolean checkbox, default true; toggle action dispatches `cashbox-updated`. |

Actions: create, update, delete (soft delete with confirmation), and activate/deactivate. Only active cashboxes are offered as targets for new income or expenses; historical entries stay visible on inactive cashboxes. All authenticated users may manage cashboxes and post entries, with `created_by = Auth::id()`; this matches the existing sales/purchases behavior because the app has no role system.

## D. Manual income (`livewire.cashbox.income.create`)

Form fields: `amount` (required numeric, min 0.01), `paymentDate` (required date, defaults to today), `method` (required, must be a `PaymentMethod` value, defaults to `cash`), `partyId` (nullable, `exists:parties,id`), `referenceNumber` (nullable string, max 100), `notes` (nullable string). The cashbox comes from the route parameter and must be active before posting.

On submit, create the single `Payment` described in section B, then redirect to `cashboxes.show` with a flash message. No `Expense` row is created.

## E. Expense entry (`livewire.cashbox.expense.create`)

Form fields: `expenseCategory` (required, must be an `ExpenseCategory` value), `amount` (required numeric, min 0.01), `expenseDate` (required date, defaults to today), `description` (nullable string, max 255), `notes` (nullable string), `method` (required, must be a `PaymentMethod` value, defaults to `cash`). The cashbox comes from the route parameter and must be active before posting.

On submit, run section B's transaction, then redirect to `cashboxes.show` with a flash message. A validation failure after the `Expense` insert must leave no partial rows: put all validation before the transaction and keep both inserts inside it.

## F. Cashbox detail and ledger (`livewire.cashbox.show`)

- Shows code, name, description, active badge, and the computed balance.
- Ledger table: date, document number, source label (section B), description/reference, method, amount in, amount out, and running balance. `WithPagination` at 10 rows, newest first.
- `#[Url]` filters: `search` (document number, reference, party name, expense description), `type` (all / income / expense), and `dateFrom`/`dateTo`. Bind with `wire:model.live.debounce.300ms` on text filters.
- Buttons link to `cashboxes.income.create` and `cashboxes.expense.create`; both redirect back here after posting.
- Missing cashbox id returns 404; inactive cashboxes render their history normally.

## G. Navigation and language

- Add a `Cashboxes` item to `resources/views/components/layout/sidebar.blade.php` using `route('cashboxes.index')`, `request()->routeIs('cashboxes.*')`, `wire:navigate`, and an SVG icon path in the same style as the warehouse item. Add `nav_cashboxes` to `lang/en/dashboard.php`.
- `lang/en/cashboxes.php`: page titles/subtitles, field labels, buttons, flash messages, status labels, balance/ledger column labels, source labels, `no_records`, and `no_entries`.
- `lang/en/expenses.php`: one key per `ExpenseCategory` value (`office`, `travel`, `entertainment`, `utilities`, `salaries`, `rent`, `maintenance`, `insurance`, `taxes`, `advertising`) — these keys are referenced by `ExpenseCategory::label()` but the file does not exist yet.

## H. Tests

### `tests/Feature/CashboxPagesTest.php`

1. Guest is redirected from `cashboxes.index` and `cashboxes.show`; missing ids return 404.
2. Index lists code, name, balance, and status; search matches code/name; no match shows `cashboxes.no_records`; pagination is 10 per page.
3. Index escapes user-supplied names/descriptions.
4. A cashbox can be created with validation on required/duplicate code and blank description stored as null.
5. A cashbox can be updated (own code passes unique; another cashbox's code fails).
6. A cashbox can be soft-deleted and deactivated/reactivated; the toggle dispatches `cashbox-updated`.
7. Sidebar links to `cashboxes.index`.

### `tests/Feature/CashboxIncomeTest.php`

8. Guest is redirected from the income form; inactive cashbox cannot be used.
9. Empty/invalid payload produces amount/date/method errors and creates no payment.
10. Posting creates one receipt payment with null sale/purchase/expense ids, the selected cashbox, method, date, reference, notes, and `DocumentNumber::next('payment')`; redirects to `cashboxes.show`.

### `tests/Feature/CashboxExpenseTest.php`

11. Guest is redirected from the expense form; inactive cashbox cannot be used.
12. Empty/invalid payload creates no expense and no payment.
13. Posting creates one expense and one paired payment (`type = payment`, `expense_id`, same amount/date/cashbox), using both document sequences, and redirects to `cashboxes.show`.
14. A failure after the expense insert leaves neither row (transaction rollback).

### `tests/Feature/CashboxLedgerTest.php`

15. Balance = opening balance + receipts − payments, scoped per cashbox; sale receipts, purchase payments, manual income, and expense payments all count exactly once.
16. Ledger shows source labels for sale, purchase, expense, and manual income rows; filters (search, type, date range) and pagination work.
17. Inactive cashbox history remains visible.
18. Dashboard `cashBalance` uses the same formula as the ledger test.

## I. Verification

- `vendor/bin/pest tests/Feature/CashboxPagesTest.php tests/Feature/CashboxIncomeTest.php tests/Feature/CashboxExpenseTest.php tests/Feature/CashboxLedgerTest.php --compact`
- `vendor/bin/pest --compact`
- `vendor/bin/pint --dirty --format agent`
- `pnpm run build` (sidebar/UI change)

The feature is complete only when all checks are green and the full suite shows no regressions.
