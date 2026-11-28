# Stock Movements Phase 2A — Warehouse Transfers Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Deliver warehouse transfers as `stock_transfers` documents with paired `OUT`/`IN` movements, override auditing, indexed/create screens, printable preview, and movement-ledger source links.

**Architecture:** Add a `stock_transfers` document and a `RecordStockTransfer` action that creates both movement legs through the phase 1 `StockMovementRecorder` inside one transaction. Livewire 4 SFCs provide the create and index screens; a controller renders the printable preview, and `StockMovementSource` links both ledger legs to that preview.

**Tech Stack:** Laravel 12 / PHP 8.5, Livewire 4 single-file components, Tailwind v4, Alpine.js, Pest, PHPStan, Laravel Pint.

**Spec:** `docs/superpowers/specs/2026-11-28-stock-movements-phase-2-design.md`

## Global Constraints

- Work from `feature/stock-movements-phase-2`; phase 1 is already committed at `290cd30` and PR #2 is open. Do not modify PR #2.
- The working tree contains an unrelated modified `AGENTS.md`; never stage or commit it.
- Livewire 4 single-file components use the `⚡` prefix and live under `resources/views/components/livewire/`.
- All new routes are inside the existing `auth` middleware group and use named routes.
- Transfer document type is exactly `stock_transfer`; prefix `STTRF`; padding `6`; reset period `monthly`; numbers render `STTRF-000001`.
- `MovementType` values are exactly `in` and `out`; quantity uses 3 decimals; unit cost uses 2 decimals.
- Source and destination warehouses must be active and different; the product must be active and `ProductType::Product`.
- Override requires a non-empty note and sets `is_override` on the document and both movements.
- Transfer index pagination is exactly 10 rows per page.
- Copy goes in `lang/en/stock_transfers.php`, `lang/en/stock_movements.php`, and `lang/en/dashboard.php`; existing keys remain.
- Every stock-changing product operation must create its movement(s) through `StockMovementRecorder` and be enclosed in one `DB::transaction()`; `Product` itself must never write stock directly.
- Use `DB::transaction()` for document-plus-movement saves and `DocumentNumber::next()` for transfer numbers; a failed second transfer leg must roll back the document, sequence increment, and first leg.
- Use Pest feature tests with factories and `Livewire::actingAs()`; write failing tests before implementation.
- Run all Artisan commands with `--no-interaction`.
- Before completion run `vendor/bin/pint --dirty --format agent`, `pnpm run build`, `vendor/bin/phpstan analyse --no-progress`, and `vendor/bin/pest --compact`.
- No new Composer or npm dependencies.

## Review Focus

- **Invalid quantity:** `0` and negative quantities must be rejected before any writes; pinned by Task 2's `zero and negative quantities are rejected`.
- **Inactive warehouses:** an inactive source or destination must be rejected with the matching field error; pinned by Task 2's `inactive warehouses are rejected`.
- **Partial transfer rollback:** a failure while recording the destination leg must leave no transfer document, no source movement, and an unconsumed sequence number; pinned by Task 2's `failed destination movement rolls back the transfer`.
- **Missing referenced transfer:** a movement whose transfer row was deleted must show the type label and no preview link; pinned by Task 6's `missing transfer reference falls back to a label`.
- **Hostile preview text:** product names and notes containing HTML must be escaped in the printable preview; pinned by Task 3's `user-supplied text is escaped in the preview`.

---

### Task 1: Transfer schema, model, factory, and document sequence

**Files:**
- Create: `database/migrations/2026_11_28_000004_create_stock_transfers_table.php`
- Create: `database/migrations/2026_11_28_000005_seed_stock_transfer_sequence.php`
- Create: `app/Models/StockTransfer.php`
- Create: `database/factories/StockTransferFactory.php`
- Create: `database/seeders/StockTransferSeeder.php`
- Create: `tests/Feature/StockTransferSchemaTest.php`
- Modify: `app/Support/DocumentNumber.php`
- Modify: `database/seeders/TestSeeder.php`

**Interfaces:**
- Consumes: existing `DocumentSequence`, `DocumentNumber`, `ResetPeriod`, `Product`, `Warehouse`, `User`, and `StockMovement` classes.
- Produces:
  - `StockTransfer` with casts `is_override: boolean` and `movement_date: date`, and relations `product()`, `sourceWarehouse()`, `destinationWarehouse()`, `creator()`, `movements()` (`morphMany(StockMovement::class, 'reference')`), `sourceMovement(): MorphOne` (warehouse = source, type = `out`), and `destinationMovement(): MorphOne` (warehouse = destination, type = `in`).
  - `StockTransferFactory` defaults: physical product, distinct warehouses, unique `STTRF-######` document number, quantity `1`, unit cost `0`, note `null`, `is_override` `false`, movement date today, and user creator.
  - `DocumentNumber::next('stock_transfer')` returns `STTRF-000001` on a fresh sequence and skips numbers already used by `StockTransfer`.

- [ ] **Step 1: Write the failing schema/sequence tests**

Create `tests/Feature/StockTransferSchemaTest.php` with `uses(RefreshDatabase::class)` and these tests:

```php
test('stock transfer schema and sequence are available', function () {
    expect(Schema::hasColumns('stock_transfers', [
        'document_number', 'product_id', 'quantity', 'source_warehouse_id',
        'destination_warehouse_id', 'unit_cost', 'note', 'is_override',
        'movement_date', 'created_by',
    ]))->toBeTrue();

    $sequence = DocumentSequence::query()->where('document_type', 'stock_transfer')->firstOrFail();

    expect($sequence->prefix)->toBe('STTRF')
        ->and($sequence->padding)->toBe(6)
        ->and($sequence->reset_period)->toBe(ResetPeriod::MONTHLY);
});

test('stock transfer numbers skip numbers already used by transfers', function () {
    $sequence = DocumentSequence::query()->where('document_type', 'stock_transfer')->firstOrFail();
    $taken = DocumentNumber::preview($sequence);
    StockTransfer::factory()->create(['document_number' => $taken]);

    expect(DocumentNumber::next('stock_transfer'))->toBe('STTRF-000002')
        ->and($sequence->refresh()->next_number)->toBe(3);
});
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `vendor/bin/pest tests/Feature/StockTransferSchemaTest.php --compact`

Expected: FAIL because the table, sequence, model, and factory do not exist.

- [ ] **Step 3: Create the migrations**

Create `2026_11_28_000004_create_stock_transfers_table.php`: unique string `document_number`, foreign keys to `products`, `warehouses` (twice), and nullable `users`, decimal `(15,3)` quantity, decimal `(15,2)` unit cost default `0`, nullable text `note`, boolean `is_override` default false, date `movement_date`, timestamps. `down()` drops the table.

Create `2026_11_28_000005_seed_stock_transfer_sequence.php`: idempotently insert `document_type = stock_transfer`, `prefix = STTRF`, `next_number = 1`, `padding = 6`, `reset_period = monthly`; `down()` deletes that row.

- [ ] **Step 4: Create the model, factory, and seeder**

Use `php artisan make:model StockTransfer --factory --seed --no-interaction`. Add the casts and relations listed in Interfaces; implement `sourceMovement()` and `destinationMovement()` as `morphOne` relations constrained by warehouse and movement type. Set factory defaults listed in Interfaces with two distinct `Warehouse::factory()` rows. Add `seedDocumentSequence('stock_transfer', 'STTRF')` to `database/seeders/TestSeeder.php`. Do not wire `StockTransferSeeder` into `DatabaseSeeder`.

- [ ] **Step 5: Extend document-number collision checking**

In `DocumentNumber::isNumberTaken()`, add `'stock_transfer' => StockTransfer::class` to the `match` and import `StockTransfer`.

- [ ] **Step 6: Run the tests to verify they pass**

Run: `vendor/bin/pest tests/Feature/StockTransferSchemaTest.php --compact`

Expected: PASS.

- [ ] **Step 7: Commit**

```bash
git add app/Models/StockTransfer.php database/factories/StockTransferFactory.php database/seeders/StockTransferSeeder.php database/migrations/2026_11_28_000004_create_stock_transfers_table.php database/migrations/2026_11_28_000005_seed_stock_transfer_sequence.php tests/Feature/StockTransferSchemaTest.php app/Support/DocumentNumber.php database/seeders/TestSeeder.php
git commit -m "feat: add stock transfer schema and sequence"
```

---

### Task 2: Transfer recording action

**Files:**
- Create: `app/Support/RecordStockTransfer.php`
- Create: `tests/Feature/RecordStockTransferTest.php`

**Interfaces:**
- Consumes: `StockTransfer`, `StockMovementRecorder::availableStock(Product $product, Warehouse $warehouse): float`, `StockMovementRecorder::record(array $attributes): StockMovement`, and `DocumentNumber::next()`.
- Produces:
  - `RecordStockTransfer::execute(array $attributes): StockTransfer` where `$attributes` has shape `{product_id: int, source_warehouse_id: int, destination_warehouse_id: int, quantity: string|float|int, unit_cost?: string|float|int|null, note?: ?string, movement_date: string, is_override?: bool, created_by?: ?int}`.
  - `RecordStockTransfer::record(array $attributes): StockTransfer` with the same shape.
  - A `transferAttributes(array $overrides = []): array` test helper returning that shape with a physical product, two warehouses, quantity `2`, unit cost omitted, today's date, and a user creator.

- [ ] **Step 1: Write the failing action tests**

Create `tests/Feature/RecordStockTransferTest.php` with `uses(RefreshDatabase::class)`, the helper, and these tests:

```php
test('transfer creates a numbered document and paired movements', function () {
    $product = Product::factory()->create(['purchase_price' => 2.50]);
    $source = Warehouse::factory()->create();
    $destination = Warehouse::factory()->create();

    StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $source->id,
        'movement_type' => MovementType::IN,
        'quantity' => 10,
    ]);

    $transfer = RecordStockTransfer::execute(transferAttributes([
        'product_id' => $product->id,
        'source_warehouse_id' => $source->id,
        'destination_warehouse_id' => $destination->id,
        'quantity' => '3',
        'note' => 'Restocking the branch.',
    ]));

    expect($transfer->document_number)->toBe('STTRF-000001')
        ->and((float) $transfer->unit_cost)->toBe(2.5)
        ->and($transfer->is_override)->toBeFalse();

    $out = $transfer->sourceMovement;
    $in = $transfer->destinationMovement;

    expect($out->movement_type)->toBe(MovementType::OUT->value)
        ->and((float) $out->balance_after)->toBe(7.0)
        ->and($in->movement_type)->toBe(MovementType::IN->value)
        ->and((float) $in->balance_after)->toBe(3.0)
        ->and((float) $out->unit_cost)->toBe(2.5)
        ->and((float) $in->unit_cost)->toBe(2.5)
        ->and($out->reference_type)->toBe(StockTransfer::class)
        ->and($out->reference_id)->toBe($transfer->id)
        ->and($in->reference_id)->toBe($transfer->id)
        ->and($out->note)->toBe('Restocking the branch.');
});

test('transfer numbers follow the stock transfer sequence', function () {
    RecordStockTransfer::execute(transferAttributes());
    RecordStockTransfer::execute(transferAttributes());

    expect(StockTransfer::query()->orderBy('id')->pluck('document_number')->all())
        ->toBe(['STTRF-000001', 'STTRF-000002']);
});

test('insufficient source stock is rejected without writes', function () {
    $product = Product::factory()->create();
    $source = Warehouse::factory()->create();
    $destination = Warehouse::factory()->create();

    StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $source->id,
        'movement_type' => MovementType::IN,
        'quantity' => 1,
    ]);

    try {
        RecordStockTransfer::execute(transferAttributes([
            'product_id' => $product->id,
            'source_warehouse_id' => $source->id,
            'destination_warehouse_id' => $destination->id,
            'quantity' => '2',
        ]));
        $this->fail('Expected an insufficient-stock validation error.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('quantity');
    }

    expect(StockTransfer::query()->count())->toBe(0)
        ->and(StockMovement::query()->count())->toBe(1)
        ->and(DocumentSequence::query()->where('document_type', 'stock_transfer')->sole()->next_number)->toBe(1);
});

test('override with a note allows negative source stock and flags both legs', function () {
    $product = Product::factory()->create();
    $source = Warehouse::factory()->create();
    $destination = Warehouse::factory()->create();

    $transfer = RecordStockTransfer::execute(transferAttributes([
        'product_id' => $product->id,
        'source_warehouse_id' => $source->id,
        'destination_warehouse_id' => $destination->id,
        'is_override' => true,
        'note' => 'Approved by the manager.',
    ]));

    expect($transfer->is_override)->toBeTrue()
        ->and($transfer->sourceMovement->is_override)->toBeTrue()
        ->and($transfer->destinationMovement->is_override)->toBeTrue()
        ->and((float) $transfer->sourceMovement->balance_after)->toBe(-2.0)
        ->and((float) $transfer->destinationMovement->balance_after)->toBe(2.0);
});

test('override without a note is rejected', function () {
    try {
        RecordStockTransfer::execute(transferAttributes(['is_override' => true, 'note' => '']));
        $this->fail('Expected an override-note validation error.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('note');
    }

    expect(StockTransfer::query()->count())->toBe(0)
        ->and(StockMovement::query()->count())->toBe(0);
});

test('same source and destination warehouses are rejected', function () {
    $warehouse = Warehouse::factory()->create();

    try {
        RecordStockTransfer::execute(transferAttributes([
            'source_warehouse_id' => $warehouse->id,
            'destination_warehouse_id' => $warehouse->id,
        ]));
        $this->fail('Expected a same-warehouse validation error.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('destination_warehouse_id');
    }

    expect(StockTransfer::query()->count())->toBe(0);
});

test('service products cannot be transferred', function () {
    $service = Product::factory()->service()->create();

    try {
        RecordStockTransfer::execute(transferAttributes(['product_id' => $service->id]));
        $this->fail('Expected a service-product validation error.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('product_id');
    }

    expect(StockTransfer::query()->count())->toBe(0);
});

test('zero and negative quantities are rejected', function (string $quantity) {
    try {
        RecordStockTransfer::execute(transferAttributes(['quantity' => $quantity]));
        $this->fail('Expected a quantity validation error.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('quantity');
    }

    expect(StockTransfer::query()->count())->toBe(0);
})->with(['zero' => ['0'], 'negative' => ['-1']]);

test('inactive warehouses are rejected', function (string $field) {
    $inactive = Warehouse::factory()->create(['is_active' => false]);
    $attributes = transferAttributes();
    $attributes[$field] = $inactive->id;

    try {
        RecordStockTransfer::execute($attributes);
        $this->fail('Expected an inactive-warehouse validation error.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey($field);
    }

    expect(StockTransfer::query()->count())->toBe(0);
})->with(['source' => ['source_warehouse_id'], 'destination' => ['destination_warehouse_id']]);

test('whitespace-only override note is rejected', function () {
    try {
        RecordStockTransfer::execute(transferAttributes(['is_override' => true, 'note' => '   ']));
        $this->fail('Expected an override-note validation error.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('note');
    }

    expect(StockTransfer::query()->count())->toBe(0);
});

test('failed destination movement rolls back the transfer', function () {
    $product = Product::factory()->create();
    $source = Warehouse::factory()->create();
    $destination = Warehouse::factory()->create();

    StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $source->id,
        'movement_type' => MovementType::IN,
        'quantity' => 5,
    ]);

    $realRecorder = app(StockMovementRecorder::class);
    $recordCalls = 0;

    $this->mock(StockMovementRecorder::class, function ($mock) use ($realRecorder, &$recordCalls): void {
        $mock->shouldReceive('availableStock')->andReturn(5.0);
        $mock->shouldReceive('record')->twice()->andReturnUsing(function (array $attributes) use ($realRecorder, &$recordCalls) {
            $recordCalls++;

            if ($recordCalls === 2) {
                throw new RuntimeException('Destination write failed.');
            }

            return $realRecorder->record($attributes);
        });
    });

    try {
        RecordStockTransfer::execute(transferAttributes([
            'product_id' => $product->id,
            'source_warehouse_id' => $source->id,
            'destination_warehouse_id' => $destination->id,
        ]));
        $this->fail('Expected the destination movement to fail.');
    } catch (RuntimeException) {
        expect($recordCalls)->toBe(2);
    }

    expect(StockTransfer::query()->count())->toBe(0)
        ->and(StockMovement::query()->count())->toBe(1)
        ->and(DocumentSequence::query()->where('document_type', 'stock_transfer')->sole()->next_number)->toBe(1);
});
```

Include imports for `App\Support\StockMovementRecorder` and `RuntimeException`.

- [ ] **Step 2: Run the tests to verify they fail**

Run: `vendor/bin/pest tests/Feature/RecordStockTransferTest.php --compact`

Expected: FAIL because `RecordStockTransfer` does not exist.

- [ ] **Step 3: Implement `RecordStockTransfer`**

Create the class with constructor property promotion for `StockMovementRecorder $recorder`, `execute()` delegating to `app(static::class)->record()`, and `record()` following the spec: validate with `Validator::make()` as `RecordStockAdjustment` does, resolve a null/omitted `unit_cost` to `(float) $product->purchase_price`, then one `DB::transaction()` that locks source/destination product-stock rows in ascending warehouse-ID order, re-checks source availability, creates the document, records the `OUT` leg then the `IN` leg, and returns the transfer. Copy quantity, resolved unit cost, note, date, creator, and override flag to both recorder calls.

- [ ] **Step 4: Run the tests to verify they pass**

Run: `vendor/bin/pest tests/Feature/RecordStockTransferTest.php --compact`

Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Support/RecordStockTransfer.php tests/Feature/RecordStockTransferTest.php
git commit -m "feat: add stock transfer recorder action"
```

---

### Task 3: Routes, language, and printable transfer preview

**Files:**
- Create: `app/Http/Controllers/StockTransferPreviewController.php`
- Create: `resources/views/stock-transfers/preview.blade.php`
- Create: `lang/en/stock_transfers.php`
- Create: `tests/Feature/StockTransferPreviewTest.php`
- Modify: `routes/web.php`

**Interfaces:**
- Consumes: `StockTransfer`, its `product`, `sourceWarehouse`, `destinationWarehouse`, `creator`, `sourceMovement`, and `destinationMovement` relations, and `Settings::all()`.
- Produces:
  - Route name `stock-transfers.preview` at `/stock-transfers/{stockTransfer}/preview`, constrained with `whereNumber('stockTransfer')`.
  - `StockTransferPreviewController::__invoke(StockTransfer $stockTransfer): View` passing `transfer`, `store` (`name`, `address`, `phone`), and `invoiceFooter`.
  - A `previewTransfer(array $overrides = []): array` test helper returning `{transfer, product, source, destination, user}`; defaults are product `Preview Widget`, source `Source Warehouse`, destination `Destination Warehouse`, quantity `4`, unit cost `2.5`, note `Approved transfer.`, override `true`, creator `Transfer Recorder`, source balance `9`, destination balance `5`; overrides accept `product_name` and `note`.
  - `lang/en/stock_transfers.php` containing all copy used by Tasks 3–5.

- [ ] **Step 1: Write the failing preview tests**

Create `tests/Feature/StockTransferPreviewTest.php` with `uses(RefreshDatabase::class)`, the `previewTransfer()` helper from Interfaces, and these tests:

```php
test('guests are redirected from the stock transfer preview', function () {
    $transfer = previewTransfer()['transfer'];

    $this->get(route('stock-transfers.preview', $transfer))
        ->assertRedirect(route('login'));
});

test('stock transfer preview renders the saved document', function () {
    ['transfer' => $transfer, 'user' => $user] = previewTransfer();

    Settings::set('company_name', 'Preview Store');
    Settings::set('company_address', '12 Stock Lane');
    Settings::set('company_phone', '555-1234');
    Settings::set('invoice_footer', 'Transfer footer.');

    $this->actingAs($user)->get(route('stock-transfers.preview', $transfer))
        ->assertOk()
        ->assertSee('STTRF-PREVIEW')
        ->assertSee('Preview Widget')
        ->assertSee('Source Warehouse')
        ->assertSee('Destination Warehouse')
        ->assertSee(__('stock_transfers.movement_out'))
        ->assertSee(__('stock_transfers.movement_in'))
        ->assertSee('4.000')
        ->assertSee('2.50')
        ->assertSee('9.000')
        ->assertSee('5.000')
        ->assertSee(__('stock_transfers.override_yes'))
        ->assertSee('Approved transfer.')
        ->assertSee('Transfer Recorder')
        ->assertSee('Preview Store')
        ->assertSee('12 Stock Lane')
        ->assertSee('555-1234')
        ->assertSee('Transfer footer.');
});

test('missing stock transfer returns 404', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('stock-transfers.preview', 999999))
        ->assertNotFound();
});

test('user-supplied text is escaped in the preview', function () {
    ['transfer' => $transfer, 'user' => $user] = previewTransfer([
        'product_name' => '<script>alert(1)</script>',
        'note' => '<script>alert(2)</script>',
    ]);

    $this->actingAs($user)->get(route('stock-transfers.preview', $transfer))
        ->assertOk()
        ->assertDontSeeHtml('<script>alert(1)</script>')
        ->assertDontSeeHtml('<script>alert(2)</script>')
        ->assertSeeHtml('&lt;script&gt;alert(1)&lt;/script&gt;')
        ->assertSeeHtml('&lt;script&gt;alert(2)&lt;/script&gt;');
});
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `vendor/bin/pest tests/Feature/StockTransferPreviewTest.php --compact`

Expected: FAIL because the route, controller, and view do not exist.

- [ ] **Step 3: Add the route and language file**

Register the preview route from Interfaces inside the existing `auth` group in `routes/web.php`, near the phase 1 stock movement routes. Create `lang/en/stock_transfers.php` with keys for index/create titles, `new_transfer`, `source_warehouse`, `destination_warehouse`, `quantity`, `unit_cost`, `date`, `note`, `is_override`, `movement_out`, `movement_in`, `balance_after`, `override_yes`, `override_no`, print labels, paper sizes, document title, footer, and validation messages `insufficient_stock`, `override_note_required`, `service_product`, and `same_warehouse`.

- [ ] **Step 4: Implement the controller and preview view**

Create `StockTransferPreviewController` per Interfaces. Create the Blade view by mirroring `resources/views/stock-adjustments/preview.blade.php`: A4/thermal toggle, print button, store header, document number, product, both warehouses, quantity, unit cost, both movement balance snapshots, override status, note, creator, and footer. Use `number_format(..., 3)` for quantity/balances and `number_format(..., 2)` for unit cost.

- [ ] **Step 5: Run the tests to verify they pass**

Run: `vendor/bin/pest tests/Feature/StockTransferPreviewTest.php --compact`

Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add app/Http/Controllers/StockTransferPreviewController.php resources/views/stock-transfers/preview.blade.php lang/en/stock_transfers.php tests/Feature/StockTransferPreviewTest.php routes/web.php
git commit -m "feat: add printable stock transfer preview"
```

---

### Task 4: New transfer form

**Files:**
- Create: `resources/views/components/livewire/stock-transfers/⚡create.blade.php`
- Create: `tests/Feature/StockTransfersCreateTest.php`
- Modify: `routes/web.php`

**Interfaces:**
- Consumes: `RecordStockTransfer::execute()`, `lang/en/stock_transfers.php`, and the route `stock-transfers.preview`.
- Produces:
  - Route name `stock-transfers.create` at `/stock-transfers/create`.
  - Livewire component `livewire.stock-transfers.create` with public properties `productId`, `sourceWarehouseId`, `destinationWarehouseId`, `quantity`, `unitCost`, `movementDate`, `note`, and `isOverride`, and a `save(): void` action.
  - A `newTransferPayload(array $overrides = []): array` test helper returning `{productId, sourceWarehouseId, destinationWarehouseId, quantity: '2', unitCost: null, movementDate: today(), note: 'Transfer test note.', isOverride: false}`.

- [ ] **Step 1: Write the failing create tests**

Create `tests/Feature/StockTransfersCreateTest.php` with `uses(RefreshDatabase::class)`, the `newTransferPayload()` helper from Interfaces, and these tests:

```php
test('guests are redirected from the new transfer form', function () {
    $this->get(route('stock-transfers.create'))->assertRedirect(route('login'));
});

test('new transfer form defaults dates and offers only active physical products and warehouses', function () {
    $user = User::factory()->create();
    Product::factory()->create(['name' => 'Active Transfer Item']);
    Product::factory()->create(['name' => 'Retired Transfer Item', 'is_active' => false]);
    Product::factory()->service()->create(['name' => 'Transfer Service']);
    Warehouse::factory()->create(['name' => 'Active Transfer Warehouse']);
    Warehouse::factory()->create(['name' => 'Retired Transfer Warehouse', 'is_active' => false]);

    $component = Livewire::actingAs($user)->test('livewire.stock-transfers.create');

    expect($component->instance()->movementDate)->toBe(today()->format('Y-m-d'));

    $component->assertSee('Active Transfer Item')
        ->assertSee('Active Transfer Warehouse')
        ->assertDontSee('Retired Transfer Item')
        ->assertDontSee('Transfer Service')
        ->assertDontSee('Retired Transfer Warehouse');
});

test('empty new transfer shows validation errors and saves nothing', function () {
    Livewire::actingAs(User::factory()->create())->test('livewire.stock-transfers.create')
        ->set('productId', '')
        ->set('sourceWarehouseId', '')
        ->set('destinationWarehouseId', '')
        ->set('quantity', '')
        ->set('movementDate', '')
        ->call('save')
        ->assertHasErrors([
            'productId' => 'required',
            'sourceWarehouseId' => 'required',
            'destinationWarehouseId' => 'required',
            'quantity' => 'required',
            'movementDate' => 'required',
        ]);

    expect(StockTransfer::query()->count())->toBe(0)
        ->and(StockMovement::query()->count())->toBe(0);
});

test('saving a transfer redirects to its printable preview', function () {
    $user = User::factory()->create();
    $product = Product::factory()->create(['purchase_price' => 2.50]);
    $source = Warehouse::factory()->create();
    $destination = Warehouse::factory()->create();

    $component = Livewire::actingAs($user)->test('livewire.stock-transfers.create')
        ->set(newTransferPayload([
            'productId' => $product->id,
            'sourceWarehouseId' => $source->id,
            'destinationWarehouseId' => $destination->id,
        ]))
        ->call('save')
        ->assertHasNoErrors();

    $transfer = StockTransfer::query()->sole();

    expect($transfer->document_number)->toBe('STTRF-000001')
        ->and($transfer->created_by)->toBe($user->id)
        ->and((float) $transfer->unit_cost)->toBe(2.5)
        ->and($transfer->sourceMovement)->not->toBeNull()
        ->and($transfer->destinationMovement)->not->toBeNull();

    $component->assertRedirect(route('stock-transfers.preview', $transfer));
});

test('source and destination warehouses must differ', function () {
    $warehouse = Warehouse::factory()->create();

    Livewire::actingAs(User::factory()->create())->test('livewire.stock-transfers.create')
        ->set(newTransferPayload([
            'sourceWarehouseId' => $warehouse->id,
            'destinationWarehouseId' => $warehouse->id,
        ]))
        ->call('save')
        ->assertHasErrors('destinationWarehouseId');

    expect(StockTransfer::query()->count())->toBe(0);
});
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `vendor/bin/pest tests/Feature/StockTransfersCreateTest.php --compact`

Expected: FAIL because the route and component do not exist.

- [ ] **Step 3: Add the route**

Register the create route from Interfaces inside the existing `auth` group in `routes/web.php`, next to the preview route.

- [ ] **Step 4: Implement the Livewire SFC**

Create the component per Interfaces. Mirror `resources/views/components/livewire/stock-movements/⚡create.blade.php`: computed option arrays for active physical products and active warehouses, Livewire validation rules, mapped `ValidationException` errors from `RecordStockTransfer`, `today()` default date, and `redirectRoute(..., navigate: true)` on success. Submit through `wire:submit="save"` and use existing `x-page-header`, `x-card`, `x-form.*`, and `x-button` components.

- [ ] **Step 5: Run the tests to verify they pass**

Run: `vendor/bin/pest tests/Feature/StockTransfersCreateTest.php --compact`

Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add resources/views/components/livewire/stock-transfers/⚡create.blade.php tests/Feature/StockTransfersCreateTest.php routes/web.php
git commit -m "feat: add stock transfer create form"
```

---

### Task 5: Transfer index and sidebar navigation

**Files:**
- Create: `resources/views/components/livewire/stock-transfers/⚡index.blade.php`
- Create: `tests/Feature/StockTransfersIndexTest.php`
- Modify: `routes/web.php`
- Modify: `resources/views/components/layout/sidebar.blade.php`
- Modify: `lang/en/dashboard.php`

**Interfaces:**
- Consumes: `StockTransfer`, `lang/en/stock_transfers.php`, and `route('stock-transfers.create')`.
- Produces:
  - Route name `stock-transfers.index` at `/stock-transfers`.
  - Livewire component `livewire.stock-transfers.index` with `#[Url]` properties `search`, `sourceWarehouse`, `destinationWarehouse`, `dateFrom`, and `dateTo`, and a computed `transfers(): LengthAwarePaginator`.
  - Sidebar item using `dashboard.nav_stock_transfers`, `route('stock-transfers.index')`, and `request()->routeIs('stock-transfers.*')`.

- [ ] **Step 1: Write the failing index tests**

Create `tests/Feature/StockTransfersIndexTest.php` with `uses(RefreshDatabase::class)` and these tests:

```php
test('guests are redirected from the stock transfer index', function () {
    $this->get(route('stock-transfers.index'))->assertRedirect(route('login'));
});

test('transfer index lists saved documents', function () {
    $user = User::factory()->create(['name' => 'Transfer Recorder']);
    $product = Product::factory()->create(['name' => 'Indexed Widget']);
    $source = Warehouse::factory()->create(['name' => 'Indexed Source']);
    $destination = Warehouse::factory()->create(['name' => 'Indexed Destination']);

    StockTransfer::factory()->create([
        'document_number' => 'STTRF-INDEX-1',
        'product_id' => $product->id,
        'source_warehouse_id' => $source->id,
        'destination_warehouse_id' => $destination->id,
        'quantity' => 3.5,
        'unit_cost' => 2.25,
        'note' => 'Indexed note',
        'is_override' => true,
        'movement_date' => '2026-11-20',
        'created_by' => $user->id,
    ]);

    Livewire::actingAs($user)->test('livewire.stock-transfers.index')
        ->assertSee('2026-11-20')
        ->assertSee('STTRF-INDEX-1')
        ->assertSee('Indexed Widget')
        ->assertSee('Indexed Source')
        ->assertSee('Indexed Destination')
        ->assertSee('3.500')
        ->assertSee('2.25')
        ->assertSee('Indexed note')
        ->assertSee('Transfer Recorder')
        ->assertSee(__('stock_transfers.override_yes'))
        ->assertSeeHtml('href="'.route('stock-transfers.preview', StockTransfer::query()->sole()).'"');
});

test('transfer filters include and exclude documents', function () {
    $user = User::factory()->create();
    $source = Warehouse::factory()->create(['name' => 'Filter Source']);
    $destination = Warehouse::factory()->create(['name' => 'Filter Destination']);
    $product = Product::factory()->create(['name' => 'Filter Widget']);

    StockTransfer::factory()->create([
        'product_id' => $product->id,
        'source_warehouse_id' => $source->id,
        'destination_warehouse_id' => $destination->id,
        'movement_date' => '2026-11-15',
    ]);
    StockTransfer::factory()->create([
        'product_id' => Product::factory()->create(['name' => 'Other Widget'])->id,
        'source_warehouse_id' => Warehouse::factory()->create(['name' => 'Other Source'])->id,
        'destination_warehouse_id' => Warehouse::factory()->create(['name' => 'Other Destination'])->id,
        'movement_date' => '2026-11-25',
    ]);

    $component = Livewire::actingAs($user)->test('livewire.stock-transfers.index');

    $component->set('search', 'Filter Widget')
        ->assertSee('Filter Widget')
        ->assertDontSee('Other Widget')
        ->set('search', '')
        ->set('sourceWarehouse', (string) $source->id)
        ->assertSee('Filter Widget')
        ->assertDontSee('Other Widget')
        ->set('sourceWarehouse', '')
        ->set('dateFrom', '2026-11-01')
        ->set('dateTo', '2026-11-20')
        ->assertSee('2026-11-15')
        ->assertDontSee('2026-11-25');
});

test('transfer index paginates at ten', function () {
    $user = User::factory()->create();

    foreach (range(0, 10) as $index) {
        StockTransfer::factory()->create([
            'document_number' => sprintf('STTRF-PAGE-%02d', $index),
            'movement_date' => now()->subDays(10 - $index)->toDateString(),
        ]);
    }

    $component = Livewire::actingAs($user)->test('livewire.stock-transfers.index');

    $component->assertSee('STTRF-PAGE-10')->assertDontSee('STTRF-PAGE-00');
    $component->call('gotoPage', 2)->assertSee('STTRF-PAGE-00');
});

test('sidebar links to the stock transfer index', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('stock-transfers.index'))
        ->assertOk()
        ->assertSeeHtml('href="'.route('stock-transfers.index').'"')
        ->assertSee(__('dashboard.nav_stock_transfers'));
});
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `vendor/bin/pest tests/Feature/StockTransfersIndexTest.php --compact`

Expected: FAIL because the route, component, and nav item do not exist.

- [ ] **Step 3: Add the route and navigation**

Register the index route from Interfaces inside the existing `auth` group in `routes/web.php`. Add `nav_stock_transfers` to `lang/en/dashboard.php`. Add a sidebar item after Stock movements in `resources/views/components/layout/sidebar.blade.php` using the exact route, active-state check, `wire:navigate`, label, and outline icon style from Interfaces.

- [ ] **Step 4: Implement the Livewire SFC**

Create the component per Interfaces. Mirror `resources/views/components/livewire/stock-movements/⚡index.blade.php`: `WithPagination`, `#[Url]` filters, computed option arrays, `WithPagination` reset on filter changes via `wire:model.live`, `with(['product', 'sourceWarehouse', 'destinationWarehouse', 'creator'])`, `latest('movement_date')->latest('id')->paginate(10)`, `x-table`, direction/override badges, document-number link to `stock-transfers.preview`, and `wire:key` on every row. The header links to `stock-transfers.create`.

- [ ] **Step 5: Run the tests to verify they pass**

Run: `vendor/bin/pest tests/Feature/StockTransfersIndexTest.php --compact`

Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add resources/views/components/livewire/stock-transfers/⚡index.blade.php tests/Feature/StockTransfersIndexTest.php routes/web.php resources/views/components/layout/sidebar.blade.php lang/en/dashboard.php
git commit -m "feat: add stock transfer index and navigation"
```

---

### Task 6: Ledger source links for transfers

**Files:**
- Modify: `app/Support/StockMovementSource.php`
- Modify: `lang/en/stock_movements.php`
- Modify: `tests/Feature/StockMovementsIndexTest.php`

**Interfaces:**
- Consumes: `StockTransfer::class`, `route('stock-transfers.preview', $transfer)`, and the existing `StockMovementSource::describe(): array{label: string, url: ?string}` contract.
- Produces: transfer movements resolve to the document number linked to the preview, with type label `stock_movements.source_stock_transfer` when the document is missing.

- [ ] **Step 1: Add failing ledger tests**

Append these tests to `tests/Feature/StockMovementsIndexTest.php`:

```php
test('transfer source links to the printable preview', function () {
    $user = User::factory()->create();
    $transfer = StockTransfer::factory()->create(['document_number' => 'STTRF-LEDGER-1']);

    stockMovementForLedger([
        'reference_type' => StockTransfer::class,
        'reference_id' => $transfer->id,
        'created_by' => $user->id,
    ]);

    Livewire::actingAs($user)
        ->test('livewire.stock-movements.index')
        ->assertSee('STTRF-LEDGER-1')
        ->assertSeeHtml('href="'.route('stock-transfers.preview', $transfer).'"');
});

test('missing transfer reference falls back to a label', function () {
    $user = User::factory()->create();

    stockMovementForLedger([
        'reference_type' => StockTransfer::class,
        'reference_id' => 999999,
        'created_by' => $user->id,
    ]);

    Livewire::actingAs($user)
        ->test('livewire.stock-movements.index')
        ->assertSee(__('stock_movements.source_stock_transfer'))
        ->assertDontSeeHtml('href="'.url('/stock-transfers/999999/preview').'"');
});
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `vendor/bin/pest tests/Feature/StockMovementsIndexTest.php --filter=transfer --compact`

Expected: FAIL because the resolver does not recognize `StockTransfer::class`.

- [ ] **Step 3: Extend the resolver and language**

Add `StockTransfer::class` to the `describe()` match using `describeDocument()` with `stock-transfers.preview`, and add the same class to `typeLabel()` returning `__('stock_movements.source_stock_transfer')`. Add `source_stock_transfer` and `new_transfer` keys to `lang/en/stock_movements.php`.

- [ ] **Step 4: Run the tests to verify they pass**

Run: `vendor/bin/pest tests/Feature/StockMovementsIndexTest.php --filter=transfer --compact`

Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Support/StockMovementSource.php lang/en/stock_movements.php tests/Feature/StockMovementsIndexTest.php
git commit -m "feat: link transfer movements to their preview"
```

---

### Task 7: Full verification

**Files:**
- None; verification only.

**Interfaces:**
- Consumes: all files from Tasks 1–6.
- Produces: green focused suites, green full suite, clean formatting, clean static analysis, and built frontend assets.

- [ ] **Step 1: Run focused suites**

Run:

```bash
vendor/bin/pest tests/Feature/StockTransferSchemaTest.php tests/Feature/RecordStockTransferTest.php tests/Feature/StockTransferPreviewTest.php tests/Feature/StockTransfersCreateTest.php tests/Feature/StockTransfersIndexTest.php tests/Feature/StockMovementsIndexTest.php tests/Feature/DocumentNumberTest.php --compact
```

Expected: PASS.

- [ ] **Step 2: Run project verification**

Run:

```bash
vendor/bin/pint --dirty --format agent
pnpm run build
vendor/bin/phpstan analyse --no-progress
vendor/bin/pest --compact
```

Expected: Pint reports no unresolved style issues, Vite build succeeds, PHPStan reports 0 errors, and the full Pest suite passes.

- [ ] **Step 3: Commit any verification-only fixes**

Stage only files changed by verification. Do **not** stage `AGENTS.md`.

```bash
git add <verification-fix-files>
git commit -m "style: apply phase 2A verification fixes"
```

Skip this commit if verification produced no changes.
