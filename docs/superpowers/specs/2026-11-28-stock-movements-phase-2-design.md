# Stock Movements Module — Phase 2 Design

- **Date:** 2026-11-28
- **Status:** Approved design, pending spec review
- **Scope owner:** MiniPOS admin area
- **Depends on:** Phase 1 stock movement foundation (`feature/stock-movements`)

## Objective

Extend the phase 1 movement ledger with the two remaining stock workflows:

1. Record warehouse transfers as first-class documents that move stock with paired `OUT` and `IN` movements.
2. Replace the placeholder Inventory tab on the reports page with real stock-on-hand balances, a low-stock summary, and a CSV export of the filtered rows.

Transfers are implemented first; reports must reflect transferred balances.

## Non-goals

- Opening-stock imports, stock-take batches, and editing or deleting transfers, movements, adjustments, sales, or purchases.
- Running-balance movement history on the reports page; the existing ledger remains the history screen.
- Date-as-of stock snapshots or historical valuation.
- Changes to sales/purchase totals, existing document numbering, or existing invoice previews beyond adding transfer links to the movement ledger.
- New roles or permissions; all routes remain behind the existing `auth` middleware.
- New Composer or npm dependencies.

## Module phases

### Phase 2A — Warehouse transfers

`stock_transfers` documents, `STTRF` numbering, `RecordStockTransfer`, transfer index/create screens, printable preview, and ledger source links.

### Phase 2B — Stock reports and export

Livewire Inventory tab on `reports.index`, `StockReport` aggregation support, low-stock summary, and `reports.stock_export` CSV route.

Implementation order is 2A then 2B. Each phase gets its own plan and verification pass.

## Conventions

- Follow phase 1 conventions: Livewire 4 single-file components (`⚡` prefix) under `resources/views/components/livewire/`, registered with `Route::livewire()` and named routes.
- Use `WithPagination`, `#[Url]` filters, `#[Computed]` query properties, and the shared `x-page-header`, `x-card`, `x-table`, `x-form.*`, `x-badge`, and `x-button` components. Add `wire:key` to every repeated row.
- Use `DB::transaction()` for every save that creates a document and its movement(s).
- Use `DocumentNumber::next()` for transfer numbers; never generate numbers inside a component.
- English copy in new/updated `lang/en/*.php` files. Prefer named routes and `route()` for all links.
- Pest feature tests with factories, `Livewire::actingAs()`, and focused reruns after each change.
- Run `vendor/bin/pint --dirty --format agent`, `pnpm run build`, `vendor/bin/phpstan analyse --no-progress`, and `vendor/bin/pest --compact` before completion.

---

## A. Data model and support classes

### New table: `stock_transfers`

| Column | Definition |
| --- | --- |
| `id` | Primary key |
| `document_number` | Unique string; generated with `DocumentNumber::next('stock_transfer')` |
| `product_id` | Foreign key to `products` |
| `quantity` | Decimal(15,3), positive |
| `source_warehouse_id` | Foreign key to `warehouses` |
| `destination_warehouse_id` | Foreign key to `warehouses`; must differ from source |
| `unit_cost` | Decimal(15,2), default `0` |
| `note` | Nullable text |
| `is_override` | Boolean, default `false` |
| `movement_date` | Date |
| `created_by` | Nullable foreign key to `users`, `nullOnDelete` |
| `timestamps` | Standard created/updated timestamps |

Create `app/Models/StockTransfer.php` with `HasFactory`, casts for `is_override` and `movement_date`, and relations: `product()`, `sourceWarehouse()`, `destinationWarehouse()`, `creator()`, and `movements()` as a `morphMany(StockMovement::class, 'reference')`. Add `sourceMovement()` and `destinationMovement()` helpers that constrain `movements()` by warehouse and `MovementType::OUT`/`IN`; `stock_movements` needs no new column.

Create the model with `php artisan make:model --factory --seed`. The seeder is created but not wired into `DatabaseSeeder`, matching the phase 1 adjustment seeder. No extra index beyond the foreign keys is needed for the transfer screens.

### Document sequence

Add an idempotent migration that inserts the `stock_transfer` sequence when absent:

- `document_type`: `stock_transfer`
- `prefix`: `STTRF`
- `next_number`: `1`
- `padding`: `6`
- `reset_period`: `ResetPeriod::MONTHLY`
- `last_reset_at`: `null`

Its `down()` removes that row. Add `seedDocumentSequence('stock_transfer', 'STTRF')` to `TestSeeder`.

Extend `DocumentNumber::isNumberTaken()` so `stock_transfer` checks `StockTransfer::class`. Numbers render as `STTRF-000001` and reset monthly through the existing mechanism.

### New action: `app/Support/RecordStockTransfer.php`

Mirror `RecordStockAdjustment`: a static `execute(array $attributes): StockTransfer` facade over an injected `StockMovementRecorder` and a `record(array $attributes): StockTransfer` method. PHPDoc array shapes describe accepted keys.

Input keys: `product_id`, `source_warehouse_id`, `destination_warehouse_id`, `quantity`, optional `unit_cost`, optional `note`, `movement_date`, optional `is_override`, and optional `created_by` (defaulting to `Auth::id()`).

Behavior:

1. Validate IDs, active status, product type, warehouse difference, quantity, date, note/override, and unit cost with `Validator::make(...)->validate()`.
2. Reject inactive products, service products, inactive warehouses, and equal source/destination warehouses with `ValidationException::withMessages()`.
3. Reject an override without a non-empty note using the same rule as adjustments.
4. In one `DB::transaction()`, lock the two product/warehouse stock rows in ascending warehouse-ID order, re-check source availability with `StockMovementRecorder::availableStock()`, and reject insufficient stock unless overriding.
5. Create `StockTransfer` with `DocumentNumber::next('stock_transfer')`.
6. Call `StockMovementRecorder` twice:
   - `OUT` from the source warehouse.
   - `IN` to the destination warehouse.
   
   Both calls use the transfer's quantity, unit cost, note, date, creator, and `is_override`, with `reference_type = StockTransfer::class` and `reference_id = transfer.id`.
7. Return the transfer.

The recorder continues to compute each leg's `balance_after` from the current signed ledger total. The `OUT` snapshot is the source balance after decrement; the `IN` snapshot is the destination balance after increment. Nested transactions use savepoints, so any failure rolls back the document, its sequence increment, and both movements together.

Unit cost defaults to the product's `purchase_price` when omitted. Both legs store the same unit cost so valuation moves with the stock.

### Updated source resolver

Extend `StockMovementSource`:

- `describe()` recognizes `StockTransfer::class`, resolves the document by ID, and returns its `document_number` linked to `stock-transfers.preview`.
- Missing transfer rows fall back to the type label with no URL.
- `typeLabel()` returns the new `stock_movements.source_stock_transfer` label.

---

## B. Routes and transfer screens

Add these routes inside the existing `auth` group in `routes/web.php`:

```php
Route::livewire('/stock-transfers', 'livewire.stock-transfers.index')->name('stock-transfers.index');
Route::livewire('/stock-transfers/create', 'livewire.stock-transfers.create')->name('stock-transfers.create');
Route::get('/stock-transfers/{stockTransfer}/preview', StockTransferPreviewController::class)
    ->whereNumber('stockTransfer')
    ->name('stock-transfers.preview');
```

### `livewire.stock-transfers.index`

`resources/views/components/livewire/stock-movements` is the phase 1 ledger folder; transfer screens use a sibling folder `resources/views/components/livewire/stock-transfers/`:

- `⚡index.blade.php`
- `⚡create.blade.php`

The index uses `WithPagination` and `#[Url]` filters: `search` (product name/code/SKU), `sourceWarehouse`, `destinationWarehouse`, `dateFrom`, and `dateTo`. It queries `StockTransfer::query()->with([...])`, orders by `movement_date` then `id` descending, and paginates at 10.

Columns: date, document number (linked to preview), product, source warehouse, destination warehouse, quantity, unit cost, override status, note, and creator. The page header links to `stock-transfers.create`.

### `livewire.stock-transfers.create`

Fields and rules:

| Field | Rules / behavior |
| --- | --- |
| `productId` | Required active `ProductType::Product` product |
| `sourceWarehouseId` | Required active warehouse |
| `destinationWarehouseId` | Required active warehouse, different from source |
| `quantity` | Required numeric, `min:0.001` |
| `unitCost` | Nullable numeric, `min:0`; empty defaults to product purchase price |
| `movementDate` | Required date; defaults to today |
| `note` | Nullable string; required when override is checked |
| `isOverride` | Boolean; allows source stock below zero when checked |

Validation and action errors are mapped to Livewire property names as phase 1 does (`source_warehouse_id` → `sourceWarehouseId`, etc.). On success, redirect with `redirectRoute('stock-transfers.preview', ['stockTransfer' => $transfer], navigate: true)`.

---

## C. Printable transfer preview

Add `app/Http/Controllers/StockTransferPreviewController.php` with an `__invoke(StockTransfer $stockTransfer): View` method that eager-loads `product`, `sourceWarehouse`, `destinationWarehouse`, `creator`, and `movements`, reads `Settings::all()`, and passes:

- `transfer`
- `store` with name, address, and phone from settings, falling back to `config('app.name')`
- `invoiceFooter` from `invoice_footer`, falling back to transfer preview footer copy

Add `resources/views/stock-transfers/preview.blade.php` mirroring `stock-adjustments/preview.blade.php`: A4/thermal toggle, print button, store header, document number, product, both warehouses, quantity, unit cost, both movement balance snapshots, override status, note, creator, and footer. Missing IDs return 404 via route-model binding.

---

## D. Stock reports and CSV export

### Routes

Add inside the existing `auth` group:

```php
Route::get('/reports/stock-export', StockReportExportController::class)->name('reports.stock_export');
```

Keep `Route::view('/reports', 'reports.index')->name('reports.index');`. The sales and expenses tabs stay unchanged. Replace only the hard-coded Inventory block with the embedded Livewire component `<livewire:livewire.reports.stock-on-hand />`.

### `app/Support/StockReport.php`

Provide a small support class with:

- `normalizeFilters(array $filters): array` — returns a typed array shape for `search`, `warehouse`, `category`, and `low_stock`; invalid or unknown IDs become `null` so the UI and CSV export behave identically.
- A filtered query builder used by both the Livewire component and export controller.
- Helpers for the low-stock summary count and value.

Rows are built from active stock products (`ProductType::Product`) joined to active warehouses with a left join to a grouped `stock_movements` aggregate:

- `quantity_on_hand = SUM(CASE WHEN movement_type = 'in' THEN quantity ELSE -quantity END)`
- `stock_value = SUM(CASE WHEN movement_type = 'in' THEN quantity * unit_cost ELSE -quantity * unit_cost END)`

Include a row when the balance is non-zero **or** the product has `min_stock > 0`. This keeps never-stocked products visible in low stock and matches the dashboard's zero-stock behavior. Low stock means `quantity_on_hand <= min_stock`.

Order rows by product name, then warehouse name, with IDs as a stable tiebreaker. There is no date filter; this is a current-snapshot report.

### `resources/views/components/livewire/reports/⚡stock-on-hand.blade.php`

Use `WithPagination` and `#[Url]` filters: `search`, `warehouse`, `category`, and `low_stock` (aliased to a `lowStockOnly` boolean property). Paginate at 10 rows, matching the movement ledger.

Display:

- A low-stock summary card with the count of low-stock rows and the total on-hand value of those rows.
- Filter controls for search, warehouse, category, and a low-stock-only checkbox/toggle.
- Columns: Product, SKU, Category, Warehouse, Stock, Min. stock, Value.
- An export button linking to `reports.stock_export` with the current filters preserved in the query string.

User-supplied product names, SKUs, categories, and warehouse names remain Blade-escaped.

### `app/Http/Controllers/StockReportExportController.php`

Handle `GET reports.stock_export`:

1. Normalize query-string filters through `StockReport::normalizeFilters()`.
2. Fetch all matching rows through the same `StockReport` query, ignoring pagination but preserving order.
3. Stream a `text/csv` response with `Content-Disposition: attachment; filename="stock-on-hand-YYYY-MM-DD.csv"`.
4. Write a header row followed by one row per matching record with the same columns as the table.
5. Use `fputcsv` and neutralize spreadsheet-formula prefixes (`=`, `+`, `-`, `@`) in text columns only; numeric columns remain numeric.

The export includes no summary/total row. Guests are redirected to login by the existing `auth` middleware.

---

## E. Navigation and language

Add a sidebar item after Stock movements in `resources/views/components/layout/sidebar.blade.php` using `route('stock-transfers.index')`, `request()->routeIs('stock-transfers.*')`, `wire:navigate`, `dashboard.nav_stock_transfers`, and a new outline icon path matching the existing sidebar style.

Language changes:

- New `lang/en/stock_transfers.php`: index/create titles, field labels, validation messages (`insufficient_stock`, `override_note_required`, `service_product`, `same_warehouse`), status labels, preview labels, print labels, paper sizes, and footer copy.
- `lang/en/stock_movements.php`: add `source_stock_transfer` and a `new_transfer` action label.
- `lang/en/dashboard.php`: add `nav_stock_transfers`.
- `lang/en/reports.php`: add low-stock, filter, empty-state, export button, and CSV column labels.

Do not rename or remove existing `reports.*`, `stock_movements.*`, or `stock_adjustments.*` keys.

---

## F. Tests

### Phase 2A

#### `tests/Feature/RecordStockTransferTest.php`

1. Creating a transfer produces `STTRF-000001`, one `OUT` leg from source, one `IN` leg to destination, correct balance snapshots, unit cost, note, reference links, and `is_override = false`.
2. Document numbers follow the sequence for consecutive transfers.
3. Insufficient source stock is rejected without creating a document, movements, or consuming a number.
4. Override with a note allows negative source stock and sets `is_override` on the document and both movements.
5. Override without a note is rejected with a `note` error and no writes.
6. Same source and destination warehouses are rejected.
7. Service products and inactive products/warehouses are rejected.

#### `tests/Feature/StockTransfersCreateTest.php`

8. Guests are redirected from `stock-transfers.create`.
9. The form offers only active physical products and active warehouses and defaults the date to today.
10. Empty required input produces validation errors and creates nothing.
11. Saving redirects to `stock-transfers.preview` and persists the document and two linked movements.

#### `tests/Feature/StockTransfersIndexTest.php`

12. Guests are redirected from `stock-transfers.index`.
13. The index lists document number, product, warehouses, quantity, unit cost, override status, note, and creator.
14. Search, warehouse, and date filters include/exclude the right transfers.
15. The index paginates at 10.
16. Both movement legs link to the transfer preview in `StockMovementsIndexTest`.

#### `tests/Feature/StockTransferPreviewTest.php`

17. Guests are redirected from the preview.
18. The preview renders document number, product, both warehouses, quantity, unit cost, both balance snapshots, override status, note, creator, store settings, and footer.
19. A missing transfer ID returns 404.

### Phase 2B

#### `tests/Feature/StockReportTest.php`

20. Guests are redirected from `reports.index`.
21. The reports page embeds `livewire.reports.stock-on-hand` and leaves sales/expenses content intact.
22. Stock-on-hand rows aggregate `IN`/`OUT` quantities and unit-cost values per product/warehouse.
23. Products with `min_stock > 0` but no movements appear as zero-stock rows.
24. Search, warehouse, category, and low-stock filters include/exclude the right rows.
25. User-supplied text in report rows is escaped.

#### `tests/Feature/StockExportTest.php`

26. Guests are redirected from `reports.stock_export`.
27. The CSV response has a header row, correct columns, and one row per matching record without pagination.
28. The export applies the same filters as the Livewire tab and uses a dated filename.
29. Invalid filter IDs are ignored the same way as in the UI.
30. Text values beginning with spreadsheet-formula prefixes are neutralized.

### Verification

- Focused Pest files after each task, then `vendor/bin/pest --compact`.
- `vendor/bin/phpstan analyse --no-progress`.
- `vendor/bin/pint --dirty --format agent`.
- `pnpm run build` because Blade/Livewire views change.

A phase is complete only when all checks are green and a fresh review finds no unresolved Critical or Important findings.

---

## Next step

After this written spec is reviewed and approved, create the phase 2A implementation plan with `writing-plans`. Do not implement phase 2 until that plan is approved and an execution method is chosen.
