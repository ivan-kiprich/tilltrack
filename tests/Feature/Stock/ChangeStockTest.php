<?php

declare(strict_types=1);

use App\Actions\Stock\ChangeStock;
use App\Enums\StockAdjustmentReason;
use App\Enums\StockMovementType;
use App\Exceptions\InsufficientStockException;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;

test('a positive change raises the quantity and records the movement', function (): void {
    $user = User::factory()->owner()->create();
    $product = Product::factory()->create(['quantity' => 5]);

    $movement = app(ChangeStock::class)->handle($product, 7, StockMovementType::StockIn, $user, null, StockAdjustmentReason::CountCorrection, 'recount');

    expect($product->quantity)->toBe(12)
        ->and($product->isDirty('quantity'))->toBeFalse()
        ->and($product->fresh()->quantity)->toBe(12)
        ->and($movement->quantity_change)->toBe(7)
        ->and($movement->quantity_after)->toBe(12)
        ->and($movement->user_id)->toBe($user->id)
        ->and($movement->note)->toBe('recount')
        ->and($movement->reason)->toBe(StockAdjustmentReason::CountCorrection);
});

test('a reference model is stored on the movement', function (): void {
    $reference = Product::factory()->create();
    $product = Product::factory()->create(['quantity' => 5]);

    $movement = app(ChangeStock::class)->handle($product, -2, StockMovementType::Sale, null, $reference);

    expect($movement->reference_type)->toBe($reference->getMorphClass())
        ->and($movement->reference_id)->toBe($reference->id)
        ->and($movement->reference->is($reference))->toBeTrue()
        ->and($movement->user_id)->toBeNull()
        ->and($product->quantity)->toBe(3);
});

test('going below zero throws and names the product without changing anything', function (): void {
    $product = Product::factory()->create(['name' => 'Green Tea', 'quantity' => 3]);

    try {
        app(ChangeStock::class)->handle($product, -4, StockMovementType::Adjustment);
        $this->fail('Expected InsufficientStockException.');
    } catch (InsufficientStockException $exception) {
        expect($exception->getMessage())->toContain('Green Tea')
            ->and($exception->product->is($product))->toBeTrue()
            ->and($exception->requestedChange)->toBe(-4)
            ->and($exception->availableQuantity)->toBe(3);
    }

    expect($product->fresh()->quantity)->toBe(3)
        ->and(StockMovement::query()->count())->toBe(0);
});

test('draining to exactly zero is allowed', function (): void {
    $product = Product::factory()->create(['quantity' => 3]);

    app(ChangeStock::class)->handle($product, -3, StockMovementType::Adjustment);

    expect($product->fresh()->quantity)->toBe(0);
});

test('a zero change is rejected', function (): void {
    $product = Product::factory()->create(['quantity' => 3]);

    expect(fn () => app(ChangeStock::class)->handle($product, 0, StockMovementType::Adjustment))
        ->toThrow(InvalidArgumentException::class, 'must not be zero');
});

test('a result above the column maximum is rejected', function (): void {
    $product = Product::factory()->create(['quantity' => ChangeStock::MAX_QUANTITY]);

    expect(fn () => app(ChangeStock::class)->handle($product, 1, StockMovementType::StockIn))
        ->toThrow(InvalidArgumentException::class, 'exceeds the maximum');

    expect($product->fresh()->quantity)->toBe(ChangeStock::MAX_QUANTITY);
});

test('archived products can still be adjusted', function (): void {
    $product = Product::factory()->create(['quantity' => 2]);
    $product->delete();

    app(ChangeStock::class)->handle($product, 5, StockMovementType::Adjustment);

    expect(Product::withTrashed()->find($product->id)->quantity)->toBe(7);
});

test('a failing movement insert rolls the quantity back', function (): void {
    $product = Product::factory()->create(['quantity' => 4]);

    StockMovement::creating(function (): never {
        throw new RuntimeException('boom');
    });

    expect(fn () => app(ChangeStock::class)->handle($product, 3, StockMovementType::StockIn))
        ->toThrow(RuntimeException::class);

    expect($product->fresh()->quantity)->toBe(4);
});
