<?php

declare(strict_types=1);

use App\Actions\Sales\RefundSale;
use App\Actions\Stock\ChangeStock;
use App\Enums\DateRangePreset;
use App\Enums\SaleStatus;
use App\Enums\StockMovementType;
use App\Exceptions\SaleNotRefundableException;
use App\Filament\Resources\Sales\Actions\RefundSaleAction;
use App\Filament\Resources\Sales\Pages\ViewSale;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleRefund;
use App\Models\SaleRefundItem;
use App\Models\StockMovement;
use App\Models\User;
use App\Settings\ShopSettings;
use App\Support\ShopPeriod;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\Repeater;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
    $this->undoRepeaterFake = Repeater::fake();
    $this->owner = User::factory()->owner()->create();
    $this->actingAs($this->owner);
});

afterEach(function (): void {
    ($this->undoRepeaterFake)();
    CarbonImmutable::setTestNow();
});

/**
 * Build a sale whose lines point to real products with known stock.
 *
 * @param  list<array{0: Product, 1: int}|array{0: Product, 1: int, 2: int}|array{0: Product, 1: int, 2: int, 3: string, 4: string}>  $lines  Product, quantity, refunded quantity, unit price, unit cost.
 * @param  array<string, mixed>  $attributes
 */
function refundableSale(array $lines, array $attributes = []): Sale
{
    $sale = Sale::factory()->create($attributes);

    foreach ($lines as $line) {
        $item = [
            'sale_id' => $sale->id,
            'product_id' => $line[0]->id,
            'quantity' => $line[1],
            'refunded_quantity' => $line[2] ?? 0,
        ];

        if (isset($line[3])) {
            $item['unit_price'] = $line[3];
            $item['unit_cost'] = $line[4];
        }

        SaleItem::factory()->create($item);
    }

    return $sale->load('items');
}

/**
 * @param  array<int|string, mixed>  $quantities
 */
function refundSaleAs(User $actor, Sale $sale, array $quantities, string $reason = 'Wrong size', bool $returnToStock = true): SaleRefund
{
    return app(RefundSale::class)->handle($actor, $sale, $quantities, $reason, $returnToStock);
}

/**
 * @return array{refunds: int, refund_items: int, movements: int, activities: int, status: string, refunded: list<int>}
 */
function refundSnapshot(Sale $sale): array
{
    return [
        'refunds' => SaleRefund::query()->count(),
        'refund_items' => SaleRefundItem::query()->count(),
        'movements' => StockMovement::query()->count(),
        'activities' => Activity::query()->count(),
        'status' => Sale::query()->findOrFail($sale->id)->status->value,
        'refunded' => SaleItem::query()->where('sale_id', $sale->id)->orderBy('id')->pluck('refunded_quantity')->all(),
    ];
}

function refundPage(Sale $sale): mixed
{
    return Livewire::test(ViewSale::class, ['record' => $sale->getRouteKey()]);
}

test('a partial refund of one line sets partially_refunded with the right amount and cost', function (): void {
    CarbonImmutable::setTestNow('2026-05-01 12:00:00');
    $sale = refundableSale([[Product::factory()->create(['quantity' => 5]), 3, 0, '10.00', '6.00']], ['total_amount' => '30.00', 'total_cost' => '18.00']);
    $item = $sale->items->first();

    $refund = refundSaleAs($this->owner, $sale, [$item->id => 1], '  Too small  ');

    expect($refund->amount)->toBe('10.00')
        ->and($refund->cost_amount)->toBe('6.00')
        ->and($refund->user_id)->toBe($this->owner->id)
        ->and($refund->reason)->toBe('Too small')
        ->and($refund->refunded_at->equalTo(now()))->toBeTrue()
        ->and($refund->items)->toHaveCount(1)
        ->and($refund->items->first()->quantity)->toBe(1)
        ->and($refund->items->first()->amount)->toBe('10.00')
        ->and($item->fresh()->refunded_quantity)->toBe(1)
        ->and($sale->status)->toBe(SaleStatus::PartiallyRefunded)
        ->and($sale->fresh()->load('refunds')->profit)->toBe('8.00');
});

test('refunding everything sets refunded, over several refunds', function (): void {
    $sale = refundableSale([[Product::factory()->create(['quantity' => 5]), 2], [Product::factory()->create(['quantity' => 5]), 1]]);
    [$a, $b] = $sale->items->all();

    refundSaleAs($this->owner, $sale, [$a->id => 2]);
    expect($sale->status)->toBe(SaleStatus::PartiallyRefunded);

    refundSaleAs($this->owner, $sale, [$b->id => 1]);
    expect($sale->status)->toBe(SaleStatus::Refunded)
        ->and(SaleRefund::query()->count())->toBe(2);

    refundPage($sale)->assertActionHidden('refund');
});

test('refunding more than the refundable quantity fails validation and writes nothing', function (): void {
    $sale = refundableSale([[Product::factory()->create(['quantity' => 5]), 3, 1]]);
    $item = $sale->items->first();
    $snapshot = refundSnapshot($sale);

    try {
        refundSaleAs($this->owner, $sale, [$item->id => 3]);
        $this->fail('Expected a validation error.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('lines.'.$item->id);
    }

    expect(refundSnapshot($sale))->toBe($snapshot);
});

test('return to stock off changes no stock and writes no movement', function (): void {
    $product = Product::factory()->create(['quantity' => 5]);
    $sale = refundableSale([[$product, 2]]);

    $refund = refundSaleAs($this->owner, $sale, [$sale->items->first()->id => 2], returnToStock: false);

    expect($product->fresh()->quantity)->toBe(5)
        ->and(StockMovement::query()->count())->toBe(0)
        ->and($refund->items->first()->returned_to_stock)->toBeFalse();
});

test('return to stock on restores the quantity and writes a refund movement referencing the refund', function (): void {
    $product = Product::factory()->create(['quantity' => 5]);
    $sale = refundableSale([[$product, 3]]);

    $refund = refundSaleAs($this->owner, $sale, [$sale->items->first()->id => 2]);

    $movement = StockMovement::query()->sole();
    expect($product->fresh()->quantity)->toBe(7)
        ->and($movement->type)->toBe(StockMovementType::Refund)
        ->and($movement->quantity_change)->toBe(2)
        ->and($movement->quantity_after)->toBe(7)
        ->and($movement->reference_type)->toBe('sale_refund')
        ->and($movement->reference_id)->toBe($refund->id)
        ->and($movement->user_id)->toBe($this->owner->id)
        ->and($refund->items->first()->returned_to_stock)->toBeTrue();
});

test('a refund counts on its refund date, not the sale date (proves the 7.1 deduct-by-refunded_at rule)', function (): void {
    $settings = app(ShopSettings::class);
    $settings->timezone = 'Europe/Kyiv';
    $settings->save();
    app()->forgetInstance(ShopSettings::class);

    CarbonImmutable::setTestNow('2026-03-10 12:00:00');
    $sale = refundableSale([[Product::factory()->create(['quantity' => 5]), 2, 0, '10.00', '4.00']], ['sold_at' => now()]);

    // 22:30 UTC on D1 is 00:30 on D2 in Kyiv (UTC+2 in March).
    CarbonImmutable::setTestNow('2026-03-10 22:30:00');
    $refund = refundSaleAs($this->owner, $sale, [$sale->items->first()->id => 1]);

    expect($refund->refunded_at->equalTo(now()))->toBeTrue()
        ->and($refund->refunded_at->equalTo($sale->sold_at))->toBeFalse();

    $sumFor = function (DateRangePreset $preset): string {
        [$start, $end] = ShopPeriod::forPreset($preset);

        return (string) (SaleRefund::query()->where('refunded_at', '>=', $start)->where('refunded_at', '<', $end)->sum('amount'));
    };

    expect((float) $sumFor(DateRangePreset::Today))->toBe(10.0)
        ->and((float) $sumFor(DateRangePreset::Yesterday))->toBe(0.0);
});

test('staff and role-less users cannot refund', function (): void {
    $staff = User::factory()->staff()->create();
    $roleless = User::factory()->create();
    $sale = refundableSale([[Product::factory()->create(['quantity' => 5]), 1]], ['user_id' => $staff->id]);
    $quantities = [$sale->items->first()->id => 1];
    $snapshot = refundSnapshot($sale);

    expect(fn () => refundSaleAs($staff, $sale, $quantities))->toThrow(AuthorizationException::class)
        ->and(fn () => refundSaleAs($roleless, $sale, $quantities))->toThrow(AuthorizationException::class)
        ->and(refundSnapshot($sale))->toBe($snapshot);

    $this->actingAs($staff)->get('/admin/sales/'.$sale->getRouteKey())->assertForbidden();
});

test('a voided sale cannot be refunded (refund half of the 6.3 test)', function (): void {
    $product = Product::factory()->create(['quantity' => 5]);
    $sale = refundableSale([[$product, 2]], ['status' => SaleStatus::Voided]);
    $snapshot = refundSnapshot($sale);

    refundPage($sale)->assertActionHidden('refund');
    expect(fn () => refundSaleAs($this->owner, $sale, [$sale->items->first()->id => 1]))->toThrow(SaleNotRefundableException::class)
        ->and(refundSnapshot($sale))->toBe($snapshot);
});

test('refunded and voided sales are refused, partially refunded ones are not', function (SaleStatus $status): void {
    $sale = refundableSale([[Product::factory()->create(['quantity' => 5]), 2, 1]], ['status' => $status]);
    $snapshot = refundSnapshot($sale);

    expect(fn () => refundSaleAs($this->owner, $sale, [$sale->items->first()->id => 1]))->toThrow(SaleNotRefundableException::class)
        ->and(refundSnapshot($sale))->toBe($snapshot);
})->with([SaleStatus::Refunded, SaleStatus::Voided]);

test('a partially refunded sale shows refund and hides void', function (): void {
    $sale = refundableSale([[Product::factory()->create(['quantity' => 5]), 2, 1]], ['status' => SaleStatus::PartiallyRefunded]);

    refundPage($sale)->assertActionVisible('refund')->assertActionHidden('void');
});

test('the reason is required and limited to 255 characters', function (string $reason): void {
    $sale = refundableSale([[Product::factory()->create(['quantity' => 5]), 2]]);
    $snapshot = refundSnapshot($sale);

    try {
        refundSaleAs($this->owner, $sale, [$sale->items->first()->id => 1], $reason);
        $this->fail('Expected a validation error.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('reason');
    }

    expect(refundSnapshot($sale))->toBe($snapshot);
})->with(['empty' => '', 'whitespace' => '   ', 'ideographic space' => "\u{3000}", 'too long' => str_repeat('a', 256)]);

test('a 255 character reason is accepted', function (): void {
    $sale = refundableSale([[Product::factory()->create(['quantity' => 5]), 2]]);

    $refund = refundSaleAs($this->owner, $sale, [$sale->items->first()->id => 1], str_repeat('a', 255));

    expect(mb_strlen($refund->reason))->toBe(255);
});

test('selecting nothing is a lines error', function (array $quantities): void {
    $sale = refundableSale([[Product::factory()->create(['quantity' => 5]), 2]]);
    $snapshot = refundSnapshot($sale);
    $quantities = $quantities === [0] ? [$sale->items->first()->id => 0] : $quantities;

    try {
        refundSaleAs($this->owner, $sale, $quantities);
        $this->fail('Expected a validation error.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('lines');
    }

    expect(refundSnapshot($sale))->toBe($snapshot);
})->with(['all zero' => [[0]], 'empty' => [[]]]);

test('foreign, unknown or malformed input is rejected without writes', function (mixed $key, mixed $value, string $errorKey): void {
    $sale = refundableSale([[Product::factory()->create(['quantity' => 5]), 2]]);
    $other = refundableSale([[Product::factory()->create(['quantity' => 5]), 2]]);
    $snapshot = refundSnapshot($sale);

    $key = match ($key) {
        'own' => $sale->items->first()->id,
        'foreign' => $other->items->first()->id,
        default => $key,
    };
    $errorKey = str_replace('{id}', (string) $key, $errorKey);

    try {
        refundSaleAs($this->owner, $sale, [$key => $value]);
        $this->fail('Expected a validation error.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey($errorKey);
    }

    expect(refundSnapshot($sale))->toBe($snapshot)
        ->and(SaleItem::query()->where('sale_id', $other->id)->value('refunded_quantity'))->toBe(0);
})->with([
    'foreign item' => ['foreign', 1, 'lines.{id}'],
    'unknown item' => [999999, 1, 'lines.999999'],
    'non-numeric key' => ['abc', 1, 'lines'],
    'zero key' => [0, 1, 'lines'],
    'negative key' => [-5, 1, 'lines'],
    'negative quantity' => ['own', -1, 'lines.{id}'],
    'decimal quantity' => ['own', '1.5', 'lines.{id}'],
    'text quantity' => ['own', 'abc', 'lines.{id}'],
    'array quantity' => ['own', [1], 'lines.{id}'],
]);

test('stock is restored for an archived product', function (): void {
    $product = Product::factory()->create(['quantity' => 5]);
    $sale = refundableSale([[$product, 2]]);
    $product->delete();

    refundSaleAs($this->owner, $sale, [$sale->items->first()->id => 2]);

    expect(Product::withTrashed()->find($product->id)->quantity)->toBe(7);
});

test('an overflowing restore rolls the whole refund back and keeps the cause', function (): void {
    $a = Product::factory()->create(['quantity' => 5]);
    $b = Product::factory()->create(['quantity' => ChangeStock::MAX_QUANTITY]);
    $sale = refundableSale([[$a, 2], [$b, 1]]);
    $snapshot = refundSnapshot($sale);

    try {
        refundSaleAs($this->owner, $sale, [$sale->items[0]->id => 2, $sale->items[1]->id => 1]);
        $this->fail('Expected a domain exception.');
    } catch (SaleNotRefundableException $exception) {
        expect($exception->getPrevious())->toBeInstanceOf(InvalidArgumentException::class);
    }

    expect($a->fresh()->quantity)->toBe(5)
        ->and(refundSnapshot($sale))->toBe($snapshot);
});

test('the refund writes an activity entry', function (): void {
    $sale = refundableSale([[Product::factory()->create(['quantity' => 5]), 2, 0, '10.00', '4.00']]);

    $refund = refundSaleAs($this->owner, $sale, [$sale->items->first()->id => 1], 'Broken');

    $activity = Activity::query()->where('log_name', 'sales')->sole();
    expect($activity->event)->toBe('refunded')
        ->and($activity->causer->is($this->owner))->toBeTrue()
        ->and($activity->subject->is($sale))->toBeTrue()
        ->and($activity->properties['old']['status'])->toBe('completed')
        ->and($activity->properties['attributes']['status'])->toBe('partially_refunded')
        ->and($activity->properties['attributes']['refund_id'])->toBe($refund->id)
        ->and($activity->properties['attributes']['amount'])->toBe('10.00')
        ->and($activity->properties['attributes']['reason'])->toBe('Broken');
});

test('the modal is prefilled with refundable lines only, then refunds and updates the page', function (): void {
    $product = Product::factory()->create(['quantity' => 5]);
    $sale = refundableSale([[$product, 3], [Product::factory()->create(['name' => 'Done Item', 'quantity' => 1]), 1, 1]]);
    $item = $sale->items->first();

    $page = refundPage($sale)->mountAction('refund');
    $lines = $page->instance()->getMountedAction()->getRawData()['lines'];

    expect($lines)->toHaveCount(1)
        ->and(collect($lines)->first())->toMatchArray(['sale_item_id' => $item->id, 'quantity' => 0, 'refundable' => 3])
        ->and($page->instance()->getMountedAction()->getRawData()['return_to_stock'])->toBeTrue();

    refundPage($sale)
        ->callAction('refund', ['lines' => ['r1' => ['sale_item_id' => $item->id, 'quantity' => 1]], 'return_to_stock' => true, 'reason' => 'Faulty'])
        ->assertHasNoFormErrors()
        ->assertNotified('Sale refunded')
        ->assertSee('Faulty')
        ->assertSee('Partially refunded')
        ->assertActionVisible('refund');

    expect($product->fresh()->quantity)->toBe(6);

    refundPage($sale)
        ->callAction('refund', ['lines' => ['r1' => ['sale_item_id' => $item->id, 'quantity' => 2]], 'return_to_stock' => false, 'reason' => 'Rest'])
        ->assertNotified('Sale refunded')
        ->assertActionHidden('refund');
});

test('the modal rejects bad quantities and reasons without writes', function (array $data): void {
    $sale = refundableSale([[Product::factory()->create(['quantity' => 5]), 2]]);
    $item = $sale->items->first();
    $snapshot = refundSnapshot($sale);

    $data['lines'] = ['r1' => ['sale_item_id' => $item->id, 'quantity' => $data['quantity'] ?? 1]];
    unset($data['quantity']);

    refundPage($sale)
        ->callAction('refund', $data + ['reason' => 'Because'])
        ->assertHasFormErrors();

    expect(refundSnapshot($sale))->toBe($snapshot);
})->with([
    'above refundable' => [['quantity' => 3]],
    'decimal' => [['quantity' => '1.5']],
    'array quantity' => [['quantity' => [1]]],
    'array reason' => [['reason' => ['x']]],
]);

test('the modal reports nothing selected on the repeater', function (): void {
    $sale = refundableSale([[Product::factory()->create(['quantity' => 5]), 2]]);
    $snapshot = refundSnapshot($sale);

    refundPage($sale)
        ->callAction('refund', ['lines' => ['r1' => ['sale_item_id' => $sale->items->first()->id, 'quantity' => 0]], 'reason' => 'Because'])
        ->assertHasFormErrors(['lines']);

    expect(refundSnapshot($sale))->toBe($snapshot);
});

test('a stale tab where another refund took the last unit is a no-op (the page rehydrates and hides the action)', function (): void {
    $sale = refundableSale([[Product::factory()->create(['quantity' => 5]), 2]]);
    $item = $sale->items->first();
    $page = refundPage($sale);

    SaleItem::query()->whereKey($item->id)->update(['refunded_quantity' => 2]);
    $snapshot = refundSnapshot($sale);

    $page->callAction('refund', ['lines' => ['r1' => ['sale_item_id' => $item->id, 'quantity' => 1]], 'reason' => 'Late'])
        ->assertNotNotified('Sale refunded');

    expect(refundSnapshot($sale))->toBe($snapshot);
});

test('a stale page does nothing when the sale was voided elsewhere', function (): void {
    $product = Product::factory()->create(['quantity' => 5]);
    $sale = refundableSale([[$product, 2]]);
    $item = $sale->items->first();
    $page = refundPage($sale);

    Sale::query()->whereKey($sale->id)->update(['status' => SaleStatus::Voided]);
    $snapshot = refundSnapshot($sale);

    $page->callAction('refund', ['lines' => ['r1' => ['sale_item_id' => $item->id, 'quantity' => 1]], 'reason' => 'Late'])
        ->assertNotNotified('Sale refunded');

    expect($product->fresh()->quantity)->toBe(5)
        ->and(refundSnapshot($sale))->toBe($snapshot);
});

test('a domain refusal during the refund becomes a notification, not an error', function (): void {
    $sale = refundableSale([[Product::factory()->create(['quantity' => ChangeStock::MAX_QUANTITY]), 1]]);
    $item = $sale->items->first();

    refundPage($sale)
        ->callAction('refund', ['lines' => ['r1' => ['sale_item_id' => $item->id, 'quantity' => 1]], 'reason' => 'Oops'])
        ->assertNotified('Sale cannot be refunded');

    expect($sale->fresh()->status)->toBe(SaleStatus::Completed)
        ->and(SaleRefund::query()->count())->toBe(0);
});

test('an item error for a line missing from the form falls back to the lines field', function (): void {
    $action = RefundSaleAction::make();
    $method = new ReflectionMethod(RefundSaleAction::class, 'formErrors');

    $errors = $method->invoke(null, ValidationException::withMessages(['lines.999' => 'Nope.', 'reason' => 'Bad.']), $action);

    expect($errors)->toHaveKeys(['mountedActions.'.$action->getNestingIndex().'.data.lines', 'mountedActions.'.$action->getNestingIndex().'.data.reason']);
});

test('an item error is mapped onto the matching modal row', function (): void {
    $sale = refundableSale([[Product::factory()->create(['quantity' => 5]), 3]]);
    $item = $sale->items->first();
    $action = refundPage($sale)->mountAction('refund')->instance()->getMountedAction();
    $rowKey = (string) array_key_first($action->getRawData()['lines']);
    $method = new ReflectionMethod(RefundSaleAction::class, 'formErrors');

    $errors = $method->invoke(null, ValidationException::withMessages(['lines.'.$item->id => 'Too many.']), $action);

    expect($errors)->toHaveKey('mountedActions.'.$action->getNestingIndex().'.data.lines.'.$rowKey.'.quantity');
});

test('a numeric string quantity is accepted', function (): void {
    $sale = refundableSale([[Product::factory()->create(['quantity' => 5]), 3]]);

    $refund = refundSaleAs($this->owner, $sale, [$sale->items->first()->id => '2']);

    expect($refund->items()->sum('quantity'))->toBe(2);
});

test('a forged array line id is a form error, not a server error', function (): void {
    $sale = refundableSale([[Product::factory()->create(['quantity' => 5]), 3], [Product::factory()->create(['quantity' => 5]), 3]]);
    $before = refundSnapshot($sale);

    refundPage($sale)
        ->callAction('refund', ['lines' => [
            'r1' => ['sale_item_id' => $sale->items->first()->id, 'quantity' => 1],
            'r2' => ['sale_item_id' => [1], 'quantity' => 1],
        ], 'reason' => 'Forged'])
        ->assertHasFormErrors();

    expect(refundSnapshot($sale))->toBe($before);
});
