<?php

use App\Enums\ResetPeriod;
use App\Models\DocumentSequence;
use App\Models\StockTransfer;
use App\Support\DocumentNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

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
