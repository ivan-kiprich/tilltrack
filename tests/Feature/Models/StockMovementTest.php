<?php

declare(strict_types=1);

use App\Enums\StockAdjustmentReason;
use App\Enums\StockMovementType;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockReceipt;
use App\Models\User;
use Illuminate\Database\ClassMorphViolationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;

test('the stock_movements table has the expected columns', function (): void {
    expect(Schema::getColumnListing('stock_movements'))->toEqualCanonicalizing([
        'id', 'product_id', 'user_id', 'type', 'quantity_change', 'quantity_after',
        'reason', 'note', 'reference_type', 'reference_id', 'created_at', 'updated_at',
    ]);

    $columns = collect(Schema::getColumns('stock_movements'))->keyBy('name');

    foreach (['user_id', 'reason', 'note', 'reference_type', 'reference_id'] as $nullable) {
        expect($columns[$nullable]['nullable'])->toBeTrue();
    }

    foreach (['product_id', 'type', 'quantity_change', 'quantity_after'] as $required) {
        expect($columns[$required]['nullable'])->toBeFalse();
    }
});

test('the stock_movements table has the expected indexes', function (): void {
    $indexes = collect(Schema::getIndexes('stock_movements'));

    foreach ([['product_id', 'created_at'], ['user_id'], ['reference_type', 'reference_id']] as $columns) {
        expect($indexes->contains(fn (array $i): bool => $i['columns'] === $columns))
            ->toBeTrue('Missing index on '.implode(',', $columns));
    }
});

test('foreign keys restrict product deletes and null out user deletes', function (): void {
    $foreignKeys = collect(Schema::getForeignKeys('stock_movements'))->keyBy(fn (array $fk): string => $fk['columns'][0]);

    expect($foreignKeys)->toHaveCount(2)
        ->and(mb_strtolower($foreignKeys['product_id']['on_delete']))->toBe('restrict')
        ->and(mb_strtolower($foreignKeys['user_id']['on_delete']))->toBe('set null');
});

test('enums and integers read back exactly', function (): void {
    $movement = StockMovement::factory()->create([
        'type' => StockMovementType::Adjustment,
        'quantity_change' => -3,
        'quantity_after' => 7,
        'reason' => StockAdjustmentReason::Damaged,
        'reference_type' => null,
        'reference_id' => null,
    ])->refresh();

    expect($movement->type)->toBe(StockMovementType::Adjustment)
        ->and($movement->reason)->toBe(StockAdjustmentReason::Damaged)
        ->and($movement->quantity_change)->toBe(-3)
        ->and($movement->quantity_after)->toBe(7)
        ->and($movement->product_id)->toBeInt();
});

test('reason and reference are null when not given', function (): void {
    $movement = StockMovement::factory()->initial()->create()->refresh();

    expect($movement->reason)->toBeNull()
        ->and($movement->reference)->toBeNull();
});

test('a product only sees its own movements', function (): void {
    $a = Product::factory()->create();
    $b = Product::factory()->create();
    $movementA = StockMovement::factory()->initial()->create(['product_id' => $a->id]);
    StockMovement::factory()->initial()->create(['product_id' => $b->id]);

    expect($a->stockMovements)->toHaveCount(1)
        ->and($a->stockMovements->first()->is($movementA))->toBeTrue()
        ->and($movementA->product->is($a))->toBeTrue();
});

test('a user sees their movements and keeps none when deleted', function (): void {
    $user = User::factory()->create();
    $movement = StockMovement::factory()->initial()->create(['user_id' => $user->id]);

    expect($user->stockMovements)->toHaveCount(1)
        ->and($movement->user->is($user))->toBeTrue();

    $user->delete();

    $this->assertDatabaseHas('stock_movements', ['id' => $movement->id, 'user_id' => null]);
    expect($movement->refresh()->user)->toBeNull();
});

test('a stock-in movement references its receipt by alias', function (): void {
    $receipt = StockReceipt::factory()->create();
    $movement = StockMovement::factory()->stockIn($receipt)->create()->refresh();

    expect($movement->reference_type)->toBe('stock_receipt')
        ->and($movement->reference)->toBeInstanceOf(StockReceipt::class)
        ->and($movement->reference->is($receipt))->toBeTrue();
    $this->assertDatabaseHas('stock_movements', ['id' => $movement->id, 'reference_type' => 'stock_receipt']);
});

test('an unmapped class cannot be used as a reference', function (): void {
    $movement = StockMovement::factory()->initial()->create();

    expect(fn () => $movement->reference()->associate(new class extends Model {}))
        ->toThrow(ClassMorphViolationException::class);
});

test('a product with movements cannot be force deleted but can be archived', function (): void {
    $product = Product::factory()->create();
    $movement = StockMovement::factory()->initial()->create(['product_id' => $product->id]);

    expect(fn () => $product->forceDelete())->toThrow(QueryException::class);

    $product->fresh()->delete();

    expect($movement->refresh()->product->is($product))->toBeTrue()
        ->and($movement->product->trashed())->toBeTrue();
});

test('every factory state produces a valid record', function (): void {
    $initial = StockMovement::factory()->initial()->create();
    $stockIn = StockMovement::factory()->stockIn()->create();
    $adjustment = StockMovement::factory()->adjustment()->create();
    $given = StockMovement::factory()->adjustment(StockAdjustmentReason::Other)->create();
    $import = StockMovement::factory()->import()->create();
    $negative = StockMovement::factory()->negative()->create();
    $orphan = StockMovement::factory()->withoutUser()->create();
    $default = StockMovement::factory()->create();

    expect($initial->type)->toBe(StockMovementType::Initial)
        ->and($initial->reference_type)->toBeNull()
        ->and($initial->reason)->toBeNull()
        ->and($stockIn->reference)->toBeInstanceOf(StockReceipt::class)
        ->and($default->reference)->toBeInstanceOf(StockReceipt::class)
        ->and($adjustment->reason)->toBeInstanceOf(StockAdjustmentReason::class)
        ->and($adjustment->quantity_change)->not->toBe(0)
        ->and($given->reason)->toBe(StockAdjustmentReason::Other)
        ->and($import->type)->toBe(StockMovementType::Import)
        ->and($import->quantity_change)->toBeGreaterThan(0)
        ->and($negative->quantity_change)->toBeLessThan(0)
        ->and($negative->quantity_after)->toBeGreaterThanOrEqual(0)
        ->and($orphan->user_id)->toBeNull();
});

test('make does not persist a receipt or movement', function (): void {
    StockMovement::factory()->make(['product_id' => 1, 'user_id' => null, 'reference_id' => 1]);

    expect(StockReceipt::query()->count())->toBe(0)
        ->and(StockMovement::query()->count())->toBe(0);
});
