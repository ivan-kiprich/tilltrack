<?php

declare(strict_types=1);

use App\Models\StockMovement;
use App\Models\StockReceipt;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;

test('the stock_receipts table has the expected columns', function (): void {
    expect(Schema::getColumnListing('stock_receipts'))
        ->toEqualCanonicalizing(['id', 'user_id', 'idempotency_key', 'note', 'received_at', 'created_at', 'updated_at']);

    $columns = collect(Schema::getColumns('stock_receipts'))->keyBy('name');

    expect($columns['note']['nullable'])->toBeTrue()
        ->and($columns['user_id']['nullable'])->toBeFalse()
        ->and($columns['received_at']['nullable'])->toBeFalse()
        ->and($columns['idempotency_key']['nullable'])->toBeTrue();
});

test('the stock_receipts table has a unique index on idempotency_key', function (): void {
    $indexes = collect(Schema::getIndexes('stock_receipts'));

    expect($indexes->contains(fn (array $i): bool => $i['columns'] === ['idempotency_key'] && $i['unique']))
        ->toBeTrue();
});

test('the stock_receipts table indexes user_id and received_at', function (): void {
    $indexes = collect(Schema::getIndexes('stock_receipts'));

    foreach (['user_id', 'received_at'] as $column) {
        expect($indexes->contains(fn (array $i): bool => $i['columns'] === [$column]))
            ->toBeTrue("Missing index on {$column}");
    }
});

test('user_id is a foreign key that restricts deletes', function (): void {
    $foreignKeys = Schema::getForeignKeys('stock_receipts');

    expect($foreignKeys)->toHaveCount(1)
        ->and($foreignKeys[0]['columns'])->toBe(['user_id'])
        ->and($foreignKeys[0]['foreign_table'])->toBe('users')
        ->and(mb_strtolower($foreignKeys[0]['on_delete']))->toBe('restrict');
});

test('a receipt belongs to its user and casts received_at to a date', function (): void {
    $user = User::factory()->create();
    $receipt = StockReceipt::factory()->create(['user_id' => $user->id])->refresh();

    expect($receipt->user->is($user))->toBeTrue()
        ->and($receipt->received_at)->toBeInstanceOf(CarbonInterface::class)
        ->and($user->stockReceipts)->toHaveCount(1);
});

test('a user with receipts cannot be deleted', function (): void {
    $receipt = StockReceipt::factory()->create();

    expect(fn () => $receipt->user->delete())->toThrow(QueryException::class);
});

test('a receipt exposes its movements through the stock_receipt alias', function (): void {
    $receipt = StockReceipt::factory()->create();
    $movement = StockMovement::factory()->stockIn($receipt)->create();
    StockMovement::factory()->initial()->create();

    expect($receipt->stockMovements)->toHaveCount(1)
        ->and($receipt->stockMovements->first()->is($movement))->toBeTrue()
        ->and($movement->reference_type)->toBe('stock_receipt');
});

test('the receipt factory produces valid records', function (): void {
    $receipt = StockReceipt::factory()->create();

    expect($receipt->exists)->toBeTrue()
        ->and($receipt->received_at->isFuture())->toBeFalse();
    $this->assertDatabaseHas('stock_receipts', ['id' => $receipt->id]);
});
