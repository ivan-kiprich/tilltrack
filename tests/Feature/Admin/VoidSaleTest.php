<?php

declare(strict_types=1);

use App\Actions\Sales\VoidSale;
use App\Actions\Stock\ChangeStock;
use App\Enums\SaleStatus;
use App\Enums\StockMovementType;
use App\Exceptions\SaleNotVoidableException;
use App\Filament\Resources\Sales\Pages\ListSales;
use App\Filament\Resources\Sales\Pages\ViewSale;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockMovement;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
    $this->owner = User::factory()->owner()->create();
    $this->actingAs($this->owner);
});

/**
 * Build a sale whose lines point to real products with known stock.
 *
 * @param  list<array{0: Product, 1: int}|array{0: Product, 1: int, 2: int}>  $lines  Product, quantity, refunded quantity.
 * @param  array<string, mixed>  $attributes
 */
function voidableSale(array $lines, array $attributes = []): Sale
{
    $sale = Sale::factory()->create($attributes);

    foreach ($lines as $line) {
        SaleItem::factory()->create([
            'sale_id' => $sale->id,
            'product_id' => $line[0]->id,
            'quantity' => $line[1],
            'refunded_quantity' => $line[2] ?? 0,
        ]);
    }

    return $sale;
}

function voidSaleAs(User $actor, Sale $sale, string $reason = 'Entered twice'): Sale
{
    return app(VoidSale::class)->handle($actor, $sale, $reason);
}

/**
 * @return array{movements: int, activities: int, status: string}
 */
function voidSnapshot(Sale $sale): array
{
    return [
        'movements' => StockMovement::query()->count(),
        'activities' => Activity::query()->count(),
        'status' => Sale::query()->findOrFail($sale->id)->status->value,
    ];
}

test('voiding restores all quantities and writes void movements referencing the sale', function (): void {
    $a = Product::factory()->create(['quantity' => 10]);
    $b = Product::factory()->create(['quantity' => 5]);
    $sale = voidableSale([[$a, 3], [$b, 1]]);
    $before = $sale->fresh()->only(['total_amount', 'total_cost']);

    voidSaleAs($this->owner, $sale);

    expect($a->fresh()->quantity)->toBe(13)
        ->and($b->fresh()->quantity)->toBe(6);

    $movements = StockMovement::query()->where('type', StockMovementType::Void)->orderBy('product_id')->get();
    expect($movements)->toHaveCount(2)
        ->and($movements->pluck('reference_id')->unique()->all())->toBe([$sale->id])
        ->and($movements->pluck('reference_type')->unique()->all())->toBe([$sale->getMorphClass()])
        ->and($movements->pluck('user_id')->unique()->all())->toBe([$this->owner->id])
        ->and($movements->pluck('quantity_change')->all())->toBe([3, 1])
        ->and($movements->pluck('quantity_after')->all())->toBe([13, 6])
        ->and($sale->items()->count())->toBe(2)
        ->and($sale->fresh()->only(['total_amount', 'total_cost']))->toBe($before);
});

test('status becomes voided with the trimmed reason, user, time and an activity entry', function (): void {
    CarbonImmutable::setTestNow('2026-05-01 12:00:00');
    $sale = voidableSale([[Product::factory()->create(['quantity' => 1]), 1]]);

    voidSaleAs($this->owner, $sale, '  Entered twice  ');

    $fresh = $sale->fresh();
    expect($fresh->status)->toBe(SaleStatus::Voided)
        ->and($fresh->void_reason)->toBe('Entered twice')
        ->and($fresh->voided_by)->toBe($this->owner->id)
        ->and($fresh->voided_at->equalTo(now()))->toBeTrue();

    $activity = Activity::query()->where('log_name', 'sales')->sole();
    expect($activity->log_name)->toBe('sales')
        ->and($activity->event)->toBe('voided')
        ->and($activity->subject->is($sale))->toBeTrue()
        ->and($activity->causer->is($this->owner))->toBeTrue()
        ->and($activity->properties['old']['status'])->toBe('completed')
        ->and($activity->properties['attributes']['status'])->toBe('voided')
        ->and($activity->properties['attributes']['void_reason'])->toBe('Entered twice')
        ->and($activity->properties['attributes']['voided_by'])->toBe($this->owner->id);

    CarbonImmutable::setTestNow();
});

test('a voided sale is excluded from totals but stays in the list (dashboard part carried to 7.1/7.2)', function (): void {
    $keep = Sale::factory()->create(['total_amount' => '10.00', 'total_cost' => '4.00']);
    $sale = voidableSale([[Product::factory()->create(['quantity' => 1]), 1]], ['total_amount' => '99.00', 'total_cost' => '1.00']);

    voidSaleAs($this->owner, $sale);

    expect(Sale::countable()->pluck('id')->all())->toBe([$keep->id]);

    $livewire = Livewire::test(ListSales::class);
    $summary = fn (string $column, string $id): mixed => $livewire->instance()->getTable()->getColumn($column)->getSummarizer($id)
        ->query($livewire->instance()->getAllTableSummaryQuery())
        ->selectedState([])
        ->getState();

    expect($summary('number', 'count'))->toBe(1)
        ->and($summary('total_amount', 'revenue'))->toBe('10.00');
    $livewire->assertCanSeeTableRecords([$sale, $keep]);
});

test('a voided sale cannot be voided again (refund half carried to 6.4)', function (): void {
    $product = Product::factory()->create(['quantity' => 5]);
    $sale = voidableSale([[$product, 2]]);
    voidSaleAs($this->owner, $sale);
    $snapshot = voidSnapshot($sale);

    expect(fn () => voidSaleAs($this->owner, $sale, 'Again'))->toThrow(SaleNotVoidableException::class);

    expect($product->fresh()->quantity)->toBe(7)
        ->and(voidSnapshot($sale))->toBe($snapshot);

    Livewire::test(ViewSale::class, ['record' => $sale->getRouteKey()])->assertActionHidden('void');
});

test('the reason is required and limited to 255 characters', function (string $reason): void {
    $sale = voidableSale([[Product::factory()->create(['quantity' => 5]), 1]]);
    $snapshot = voidSnapshot($sale);

    try {
        voidSaleAs($this->owner, $sale, $reason);
        $this->fail('Expected a validation error.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('reason');
    }

    expect(voidSnapshot($sale))->toBe($snapshot);
})->with(['empty' => '', 'whitespace' => "  \t ", 'too long' => str_repeat('a', 256)]);

test('a 255 character reason is accepted', function (): void {
    $sale = voidableSale([[Product::factory()->create(['quantity' => 5]), 1]]);

    expect(voidSaleAs($this->owner, $sale, str_repeat('a', 255))->status)->toBe(SaleStatus::Voided);
});

test('the modal requires a reason and rejects whitespace without writing anything', function (): void {
    $sale = voidableSale([[Product::factory()->create(['quantity' => 5]), 1]]);
    $snapshot = voidSnapshot($sale);
    $page = fn (): mixed => Livewire::test(ViewSale::class, ['record' => $sale->getRouteKey()]);

    $page()->callAction('void', ['reason' => ''])->assertHasFormErrors(['reason' => 'required']);
    $page()->callAction('void', ['reason' => '   '])->assertHasFormErrors(['reason']);

    expect(voidSnapshot($sale))->toBe($snapshot);
});

test('a non-string reason is a validation error, not a server error', function (): void {
    $sale = voidableSale([[Product::factory()->create(['quantity' => 5]), 1]]);
    $snapshot = voidSnapshot($sale);

    Livewire::test(ViewSale::class, ['record' => $sale->getRouteKey()])
        ->callAction('void', ['reason' => ['x']])
        ->assertHasFormErrors(['reason']);

    expect(voidSnapshot($sale))->toBe($snapshot);
});

test('a reason of unicode whitespace only is rejected by the action and shown on the modal field', function (): void {
    $sale = voidableSale([[Product::factory()->create(['quantity' => 5]), 1]]);
    $snapshot = voidSnapshot($sale);

    Livewire::test(ViewSale::class, ['record' => $sale->getRouteKey()])
        ->callAction('void', ['reason' => "\u{3000}"])
        ->assertHasFormErrors(['reason']);

    expect(voidSnapshot($sale))->toBe($snapshot);
});

test('sales that are not completed cannot be voided', function (SaleStatus $status): void {
    $product = Product::factory()->create(['quantity' => 5]);
    $sale = voidableSale([[$product, 2]], ['status' => $status]);
    $snapshot = voidSnapshot($sale);

    Livewire::test(ViewSale::class, ['record' => $sale->getRouteKey()])->assertActionHidden('void');
    expect(fn () => voidSaleAs($this->owner, $sale))->toThrow(SaleNotVoidableException::class)
        ->and($product->fresh()->quantity)->toBe(5)
        ->and(voidSnapshot($sale))->toBe($snapshot);
})->with([SaleStatus::PartiallyRefunded, SaleStatus::Refunded, SaleStatus::Voided]);

test('staff and role-less users cannot void', function (): void {
    $staff = User::factory()->staff()->create();
    $roleless = User::factory()->create();
    $sale = voidableSale([[Product::factory()->create(['quantity' => 5]), 1]], ['user_id' => $staff->id]);
    $snapshot = voidSnapshot($sale);

    expect(fn () => voidSaleAs($staff, $sale))->toThrow(AuthorizationException::class)
        ->and(fn () => voidSaleAs($roleless, $sale))->toThrow(AuthorizationException::class)
        ->and(voidSnapshot($sale))->toBe($snapshot);

    $this->actingAs($staff)->get('/admin/sales/'.$sale->getRouteKey())->assertForbidden();
});

test('the owner voids through the modal and the page shows the void details', function (): void {
    $product = Product::factory()->create(['quantity' => 5]);
    $sale = voidableSale([[$product, 2]]);

    Livewire::test(ViewSale::class, ['record' => $sale->getRouteKey()])
        ->callAction('void', ['reason' => 'Mistake'])
        ->assertHasNoFormErrors()
        ->assertNotified('Sale voided')
        ->assertActionHidden('void')
        ->assertSee('Mistake');

    expect($product->fresh()->quantity)->toBe(7);
});

test('a stale page does nothing when the sale was voided elsewhere', function (): void {
    $product = Product::factory()->create(['quantity' => 5]);
    $sale = voidableSale([[$product, 2]]);
    $page = Livewire::test(ViewSale::class, ['record' => $sale->getRouteKey()]);

    Sale::query()->whereKey($sale->id)->update(['status' => SaleStatus::Voided]);
    $movements = StockMovement::query()->count();

    $page->callAction('void', ['reason' => 'Mistake'])->assertNotNotified('Sale voided');

    expect($product->fresh()->quantity)->toBe(5)
        ->and(StockMovement::query()->count())->toBe($movements);
});

test('a domain refusal during the void becomes a notification, not an error', function (): void {
    $sale = voidableSale([[Product::factory()->create(['quantity' => ChangeStock::MAX_QUANTITY]), 1]]);

    Livewire::test(ViewSale::class, ['record' => $sale->getRouteKey()])
        ->callAction('void', ['reason' => 'Mistake'])
        ->assertNotified('Sale cannot be voided');

    expect($sale->fresh()->status)->toBe(SaleStatus::Completed);
});

test('stock is restored for an archived product', function (): void {
    $product = Product::factory()->create(['quantity' => 5]);
    $sale = voidableSale([[$product, 2]]);
    $product->delete();

    voidSaleAs($this->owner, $sale);

    expect(Product::withTrashed()->find($product->id)->quantity)->toBe(7)
        ->and(StockMovement::query()->where('type', StockMovementType::Void)->count())->toBe(1);
});

test('already refunded quantities are not restored and empty lines are skipped', function (): void {
    $a = Product::factory()->create(['quantity' => 5]);
    $b = Product::factory()->create(['quantity' => 5]);
    $sale = voidableSale([[$a, 3, 1], [$b, 2, 2]]);

    voidSaleAs($this->owner, $sale);

    expect($a->fresh()->quantity)->toBe(7)
        ->and($b->fresh()->quantity)->toBe(5)
        ->and(StockMovement::query()->where('type', StockMovementType::Void)->count())->toBe(1);
});

test('an overflowing restore rolls the whole void back', function (): void {
    $a = Product::factory()->create(['quantity' => 5]);
    $b = Product::factory()->create(['quantity' => ChangeStock::MAX_QUANTITY]);
    $sale = voidableSale([[$a, 2], [$b, 1]]);
    $snapshot = voidSnapshot($sale);

    expect(fn () => voidSaleAs($this->owner, $sale))->toThrow(SaleNotVoidableException::class)
        ->and($a->fresh()->quantity)->toBe(5)
        ->and(voidSnapshot($sale))->toBe($snapshot);
});
