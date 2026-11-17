<?php

declare(strict_types=1);

use App\Actions\Stock\AdjustStock;
use App\Enums\StockAdjustmentMode;
use App\Enums\StockAdjustmentReason;
use App\Enums\StockMovementType;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function adjust(User $actor, Product $product, StockAdjustmentMode $mode, int $amount, StockAdjustmentReason $reason = StockAdjustmentReason::CountCorrection, ?string $note = null): StockMovement
{
    return app(AdjustStock::class)->handle($actor, $product, $mode, $amount, $reason, $note);
}

beforeEach(function (): void {
    $this->owner = User::factory()->owner()->create();
    $this->actingAs($this->owner);
    $this->product = Product::factory()->create(['quantity' => 10]);
});

test('a negative change removes stock and records an adjustment movement', function (): void {
    $movement = adjust($this->owner, $this->product, StockAdjustmentMode::ChangeBy, -3, StockAdjustmentReason::Damaged, '  broken  ');

    expect($this->product->fresh()->quantity)->toBe(7)
        ->and($this->product->quantity)->toBe(7)
        ->and($movement->type)->toBe(StockMovementType::Adjustment)
        ->and($movement->quantity_change)->toBe(-3)
        ->and($movement->quantity_after)->toBe(7)
        ->and($movement->reason)->toBe(StockAdjustmentReason::Damaged)
        ->and($movement->note)->toBe('broken')
        ->and($movement->user_id)->toBe($this->owner->id);
});

test('a positive change adds stock', function (): void {
    adjust($this->owner, $this->product, StockAdjustmentMode::ChangeBy, 5);

    expect($this->product->fresh()->quantity)->toBe(15);
});

test('set count computes the delta against the current quantity', function (): void {
    $movement = adjust($this->owner, $this->product, StockAdjustmentMode::SetCount, 4);

    expect($this->product->fresh()->quantity)->toBe(4)
        ->and($movement->quantity_change)->toBe(-6);
});

test('set count of zero empties the stock', function (): void {
    adjust($this->owner, $this->product, StockAdjustmentMode::SetCount, 0);

    expect($this->product->fresh()->quantity)->toBe(0);
});

test('set count uses the locked quantity, not the stale model', function (): void {
    $stale = Product::query()->find($this->product->id);
    Product::query()->whereKey($this->product->id)->update(['quantity' => 20]);

    $movement = adjust($this->owner, $stale, StockAdjustmentMode::SetCount, 25);

    expect($movement->quantity_change)->toBe(5)
        ->and($this->product->fresh()->quantity)->toBe(25);
});

test('a removal below zero is refused', function (): void {
    expect(fn () => adjust($this->owner, $this->product, StockAdjustmentMode::ChangeBy, -11))
        ->toThrow(ValidationException::class, 'Only 10 in stock');

    expect($this->product->fresh()->quantity)->toBe(10)
        ->and(StockMovement::query()->count())->toBe(0);
});

test('a result above the maximum quantity is refused', function (): void {
    Product::query()->whereKey($this->product->id)->update(['quantity' => 4294967295]);

    expect(fn () => adjust($this->owner, $this->product, StockAdjustmentMode::ChangeBy, 1))
        ->toThrow(ValidationException::class, 'exceed the maximum');
});

test('a zero change is refused in both modes', function (StockAdjustmentMode $mode, int $amount, string $message): void {
    expect(fn () => adjust($this->owner, $this->product, $mode, $amount))
        ->toThrow(ValidationException::class, $message);

    expect(StockMovement::query()->count())->toBe(0);
})->with([
    'change by zero' => [StockAdjustmentMode::ChangeBy, 0, 'must not be zero'],
    'count equals current' => [StockAdjustmentMode::SetCount, 10, 'nothing to adjust'],
]);

test('amount range is validated', function (StockAdjustmentMode $mode, int $amount): void {
    try {
        adjust($this->owner, $this->product, $mode, $amount);
        $this->fail('Expected validation exception.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('amount');
    }
})->with([
    'negative count' => [StockAdjustmentMode::SetCount, -1],
    'count too large' => [StockAdjustmentMode::SetCount, 2147483648],
    'change too large' => [StockAdjustmentMode::ChangeBy, 2147483648],
    'change too small' => [StockAdjustmentMode::ChangeBy, -2147483648],
]);

test('a delta beyond the 32-bit movement column is refused', function (): void {
    Product::query()->whereKey($this->product->id)->update(['quantity' => 4000000000]);

    expect(fn () => adjust($this->owner, $this->product, StockAdjustmentMode::SetCount, 0))
        ->toThrow(ValidationException::class, 'too large');
});

test('reason other requires a note and the note is capped at 255 characters', function (): void {
    expect(fn () => adjust($this->owner, $this->product, StockAdjustmentMode::ChangeBy, 1, StockAdjustmentReason::Other, '   '))
        ->toThrow(ValidationException::class, 'note is required');

    expect(fn () => adjust($this->owner, $this->product, StockAdjustmentMode::ChangeBy, 1, StockAdjustmentReason::Damaged, str_repeat('a', 256)))
        ->toThrow(ValidationException::class, 'longer than 255');

    adjust($this->owner, $this->product, StockAdjustmentMode::ChangeBy, 1, StockAdjustmentReason::Damaged, str_repeat('a', 255));
    expect($this->product->fresh()->quantity)->toBe(11);
});

test('an archived product is refused', function (): void {
    $this->product->delete();

    expect(fn () => adjust($this->owner, $this->product, StockAdjustmentMode::ChangeBy, 1))
        ->toThrow(ValidationException::class, 'archived');
});

test('a hard-deleted product is refused', function (): void {
    $product = Product::query()->find($this->product->id);
    $this->product->forceDelete();

    expect(fn () => adjust($this->owner, $product, StockAdjustmentMode::ChangeBy, 1))
        ->toThrow(ValidationException::class, 'no longer exists');
});

test('staff cannot adjust stock', function (): void {
    expect(fn () => adjust(User::factory()->staff()->create(), $this->product, StockAdjustmentMode::ChangeBy, 1))
        ->toThrow(AuthorizationException::class);
});

// ---- UI ----

test('the list row action adjusts stock', function (): void {
    Livewire::test(ListProducts::class)
        ->callAction(TestAction::make('adjustStock')->table($this->product), [
            'mode' => StockAdjustmentMode::SetCount->value,
            'amount' => 3,
            'reason' => StockAdjustmentReason::CountCorrection->value,
        ])
        ->assertHasNoActionErrors()
        ->assertNotified('Stock adjusted');

    expect($this->product->fresh()->quantity)->toBe(3);
});

test('domain errors land on the modal fields', function (): void {
    Livewire::test(ListProducts::class)
        ->callAction(TestAction::make('adjustStock')->table($this->product), [
            'mode' => StockAdjustmentMode::ChangeBy->value,
            'amount' => -50,
            'reason' => StockAdjustmentReason::Damaged->value,
        ])
        ->assertHasActionErrors(['amount']);

    expect($this->product->fresh()->quantity)->toBe(10);
});

test('the modal requires a note for reason other', function (): void {
    Livewire::test(ListProducts::class)
        ->callAction(TestAction::make('adjustStock')->table($this->product), [
            'mode' => StockAdjustmentMode::ChangeBy->value,
            'amount' => 1,
            'reason' => StockAdjustmentReason::Other->value,
        ])
        ->assertHasActionErrors(['note' => 'required']);
});

test('the row action is hidden for archived products and for staff', function (): void {
    $archived = Product::factory()->create();
    $archived->delete();

    Livewire::test(ListProducts::class)
        ->assertActionVisible(TestAction::make('adjustStock')->table($this->product));

    $this->actingAs(User::factory()->staff()->create());
    expect(Gate::allows('create', StockMovement::class))->toBeFalse();
});

test('the edit page hint action adjusts stock and refreshes the quantity display', function (): void {
    Livewire::test(EditProduct::class, ['record' => $this->product->getKey()])
        ->assertSee('Adjust stock')
        ->assertSee('Receive stock')
        ->callAction(TestAction::make('adjustStock')->schemaComponent('quantity_display'), [
            'mode' => StockAdjustmentMode::ChangeBy->value,
            'amount' => 5,
            'reason' => StockAdjustmentReason::CountCorrection->value,
        ])
        ->assertHasNoActionErrors()
        ->assertSet('data.quantity_display', 15);

    expect($this->product->fresh()->quantity)->toBe(15);
});

test('edit page errors land on the modal fields', function (): void {
    Livewire::test(EditProduct::class, ['record' => $this->product->getKey()])
        ->callAction(TestAction::make('adjustStock')->schemaComponent('quantity_display'), [
            'mode' => StockAdjustmentMode::ChangeBy->value,
            'amount' => -99,
            'reason' => StockAdjustmentReason::Damaged->value,
        ])
        ->assertHasActionErrors(['amount']);
});
