<?php

use App\Enums\PaymentType;
use App\Models\Cashbox;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Database\QueryException as DatabaseQueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('cashboxes page route exists and requires auth', function () {
    expect(route('cashboxes.index'))->toBe(url('/cashboxes'));

    $this->get(route('cashboxes.index'))->assertRedirect(route('login'));
});

test('cashbox show route requires auth', function () {
    $cashbox = Cashbox::factory()->create();

    expect(route('cashboxes.show', $cashbox))->toBe(url('/cashboxes/'.$cashbox->id));

    $this->get(route('cashboxes.show', $cashbox))->assertRedirect(route('login'));
});

test('cashboxes page lists code name balance and status', function () {
    $user = User::factory()->create();
    $cashbox = Cashbox::factory()->create([
        'code' => 'CASH-001',
        'name' => 'Main Safe',
        'opening_balance' => 100,
    ]);
    Payment::factory()->create([
        'cashbox_id' => $cashbox->id,
        'type' => PaymentType::recipt,
        'amount' => 40,
    ]);
    Payment::factory()->create([
        'cashbox_id' => $cashbox->id,
        'type' => PaymentType::payment,
        'amount' => 25,
    ]);
    Cashbox::factory()->create([
        'name' => 'Back Office',
        'opening_balance' => 12.50,
        'is_active' => false,
    ]);

    Livewire::actingAs($user)
        ->test('livewire.cashbox.index')
        ->assertSee(__('cashboxes.code'))
        ->assertSee(__('cashboxes.name'))
        ->assertSee(__('cashboxes.balance'))
        ->assertSee(__('cashboxes.status'))
        ->assertSee('CASH-001')
        ->assertSee('Main Safe')
        ->assertSee(number_format(115, 2))
        ->assertSee(__('cashboxes.active'))
        ->assertSee('Back Office')
        ->assertSee(number_format(12.50, 2))
        ->assertSee(__('cashboxes.inactive'));
});

test('cashboxes search matches the given field', function (string $value) {
    $user = User::factory()->create();
    Cashbox::factory()->create([
        'code' => 'CASH-1111',
        'name' => 'Central Safe',
    ]);
    Cashbox::factory()->create([
        'code' => 'CASH-2222',
        'name' => 'North Safe',
    ]);

    Livewire::actingAs($user)
        ->test('livewire.cashbox.index')
        ->set('search', $value)
        ->assertSee('Central Safe')
        ->assertDontSee('North Safe');
})->with([
    'code' => ['CASH-1111'],
    'name' => ['Central'],
]);

test('cashboxes search with no match shows the empty state', function () {
    $user = User::factory()->create();
    Cashbox::factory()->create(['name' => 'Central Safe']);

    Livewire::actingAs($user)
        ->test('livewire.cashbox.index')
        ->set('search', 'zzzz')
        ->assertSee(__('cashboxes.no_records'));
});

test('cashbox search treats like wildcards as literal characters', function (string $search, string $matching, string $other) {
    $user = User::factory()->create();
    Cashbox::factory()->create(['name' => $matching]);
    Cashbox::factory()->create(['name' => $other]);

    Livewire::actingAs($user)
        ->test('livewire.cashbox.index')
        ->set('search', $search)
        ->assertSee($matching)
        ->assertDontSee($other);
})->with([
    'percent' => ['50% Special', 'Target 50% Special', 'Target 50X Special'],
    'underscore' => ['A_B Special', 'Target A_B Special', 'Target AXB Special'],
    'backslash' => ['A\\B Special', 'Target A\\B Special', 'Target AB Special'],
]);

test('cashboxes index paginates at ten records', function () {
    $user = User::factory()->create();

    foreach (range(1, 11) as $number) {
        Cashbox::factory()->create(['name' => sprintf('Cashbox %02d', $number)]);
    }

    Livewire::actingAs($user)
        ->test('livewire.cashbox.index')
        ->assertSee('Cashbox 11')
        ->assertDontSee('Cashbox 01');
});

test('changing search resets the cashbox list to the first page', function () {
    $user = User::factory()->create();
    Cashbox::factory()->create(['name' => 'Target Safe']);
    foreach (range(1, 10) as $number) {
        Cashbox::factory()->create(['name' => sprintf('Other Safe %02d', $number)]);
    }

    Livewire::actingAs($user)
        ->test('livewire.cashbox.index')
        ->call('gotoPage', 2)
        ->assertDontSee('Other Safe 10')
        ->set('search', 'Target')
        ->assertSee('Target Safe')
        ->assertSet('paginators.page', 1);
});

test('cashbox list refreshes when an event fires', function () {
    $user = User::factory()->create();
    $cashbox = Cashbox::factory()->create(['name' => 'Before Update']);

    $component = Livewire::actingAs($user)->test('livewire.cashbox.index');

    expect($component->html())->toContain('Before Update');

    $cashbox->update(['name' => 'After Update']);

    $component->dispatch('cashbox-created');
    $component->dispatch('cashbox-updated');

    expect($component->html())->toContain('After Update');
});

test('cashboxes index escapes user supplied content', function () {
    $user = User::factory()->create();
    $code = '<b>xss</b>';
    $name = '<script>alert("xss")</script>';
    Cashbox::factory()->create(['code' => $code, 'name' => $name]);

    Livewire::actingAs($user)->test('livewire.cashbox.index')
        ->assertSee(e($code), false)
        ->assertSee(e($name), false)
        ->assertDontSee($code, false)
        ->assertDontSee($name, false);
});

test('a cashbox can be created', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test('livewire.cashbox.actions.create')
        ->set('code', 'CASH-TEST')
        ->set('name', 'Test Cashbox')
        ->set('description', 'Front counter')
        ->set('openingBalance', '250.75')
        ->set('isActive', false)
        ->call('create')
        ->assertDispatched('cashbox-created')
        ->assertHasNoErrors();

    $cashbox = Cashbox::where('code', 'CASH-TEST')->firstOrFail();

    expect($cashbox->name)->toBe('Test Cashbox')
        ->and($cashbox->description)->toBe('Front counter')
        ->and((float) $cashbox->opening_balance)->toBe(250.75)
        ->and($cashbox->is_active)->toBeFalse();
});

test('cashbox creation validates required fields and duplicate code', function () {
    Cashbox::factory()->create(['code' => 'CASH-TAKEN']);
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test('livewire.cashbox.actions.create')
        ->set('code', 'CASH-TAKEN')
        ->set('name', '')
        ->set('openingBalance', '')
        ->call('create')
        ->assertHasErrors([
            'code' => 'unique',
            'name' => 'required',
            'openingBalance' => 'required',
        ])
        ->assertNotDispatched('cashbox-created');
});

test('cashbox creation stores a blank description as null', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test('livewire.cashbox.actions.create')
        ->set('code', 'CASH-BLANK')
        ->set('name', 'Blank Description')
        ->set('description', '   ')
        ->set('openingBalance', '0')
        ->call('create')
        ->assertHasNoErrors();

    expect(Cashbox::where('code', 'CASH-BLANK')->firstOrFail()->description)->toBeNull();
});

test('a cashbox can be updated', function () {
    $user = User::factory()->create();
    $cashbox = Cashbox::factory()->create(['name' => 'Old Name']);

    Livewire::actingAs($user)
        ->test('livewire.cashbox.actions.update', ['cashbox' => $cashbox])
        ->assertSet('name', 'Old Name')
        ->set('name', 'New Name')
        ->set('description', 'Updated description')
        ->set('openingBalance', '75.50')
        ->call('update')
        ->assertDispatched('cashbox-updated')
        ->assertHasNoErrors();

    $cashbox->refresh();

    expect($cashbox->name)->toBe('New Name')
        ->and($cashbox->description)->toBe('Updated description')
        ->and((float) $cashbox->opening_balance)->toBe(75.50);
});

test('keeping its own code passes unique validation on cashbox update', function () {
    $user = User::factory()->create();
    $cashbox = Cashbox::factory()->create(['code' => 'CASH-KEEP']);

    Livewire::actingAs($user)
        ->test('livewire.cashbox.actions.update', ['cashbox' => $cashbox])
        ->set('name', 'Renamed Cashbox')
        ->call('update')
        ->assertHasNoErrors();

    expect($cashbox->refresh()->code)->toBe('CASH-KEEP');
});

test('cashbox update rejects a code used by another cashbox', function () {
    Cashbox::factory()->create(['code' => 'CASH-OTHER']);
    $cashbox = Cashbox::factory()->create();
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test('livewire.cashbox.actions.update', ['cashbox' => $cashbox])
        ->set('code', 'CASH-OTHER')
        ->call('update')
        ->assertHasErrors(['code' => 'unique'])
        ->assertNotDispatched('cashbox-updated');
});

test('a cashbox can be soft deleted', function () {
    $user = User::factory()->create();
    $cashbox = Cashbox::factory()->create(['name' => 'Doomed Cashbox']);

    Livewire::actingAs($user)
        ->test('livewire.cashbox.actions.delete', ['cashbox' => $cashbox])
        ->call('delete')
        ->assertDispatched('cashbox-deleted');

    expect($cashbox->refresh()->trashed())->toBeTrue()
        ->and(Cashbox::where('name', 'Doomed Cashbox')->exists())->toBeFalse();
});

test('a cashbox with history can be soft deleted but not hard deleted', function () {
    $user = User::factory()->create();
    $cashbox = Cashbox::factory()->create();
    Payment::factory()->create(['cashbox_id' => $cashbox->id]);

    Livewire::actingAs($user)
        ->test('livewire.cashbox.actions.delete', ['cashbox' => $cashbox])
        ->call('delete')
        ->assertDispatched('cashbox-deleted');

    expect($cashbox->refresh()->trashed())->toBeTrue()
        ->and(Cashbox::withTrashed()->find($cashbox->id))->not->toBeNull()
        ->and((int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys)->toBe(1);

    expect(fn () => $cashbox->forceDelete())->toThrow(DatabaseQueryException::class);

    expect(Cashbox::withTrashed()->find($cashbox->id))->not->toBeNull()
        ->and(Payment::count())->toBe(1);
});

test('deactivating a cashbox dispatches cashbox-updated', function () {
    $user = User::factory()->create();
    $cashbox = Cashbox::factory()->create(['name' => 'Old Safe']);

    Livewire::actingAs($user)
        ->test('livewire.cashbox.index')
        ->call('toggleActive', $cashbox->id)
        ->assertDispatched('cashbox-updated');

    expect($cashbox->refresh()->is_active)->toBeFalse();
});

test('activating a cashbox dispatches cashbox-updated', function () {
    $user = User::factory()->create();
    $cashbox = Cashbox::factory()->create([
        'name' => 'Returning Safe',
        'is_active' => false,
    ]);

    Livewire::actingAs($user)
        ->test('livewire.cashbox.index')
        ->call('toggleActive', $cashbox->id)
        ->assertDispatched('cashbox-updated');

    expect($cashbox->refresh()->is_active)->toBeTrue();
});

test('sidebar links to the cashboxes index', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/dashboard')
        ->assertOk()
        ->assertSee(route('cashboxes.index'))
        ->assertSee(__('dashboard.nav_cashboxes'));
});
