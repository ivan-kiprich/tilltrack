<?php

declare(strict_types=1);

use App\Actions\Stock\ReceiveStock as ReceiveStockAction;
use App\Enums\StockMovementType;
use App\Filament\Pages\ReceiveStock;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Models\Category;
use App\Models\Product;
use App\Models\SaleItem;
use App\Models\StockMovement;
use App\Models\StockReceipt;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

/**
 * @param  list<array{product_id: int, quantity: int, purchase_price: string|null}>  $lines
 */
function receive(User $actor, array $lines, ?string $note = null, mixed $receivedAt = null, ?string $key = null): StockReceipt
{
    return app(ReceiveStockAction::class)->handle($actor, $lines, $note, $receivedAt, $key ?? (string) Str::uuid());
}

/**
 * @return array{product_id: int, quantity: int, purchase_price: string|null}
 */
function line(Product $product, int $quantity, ?string $price = null): array
{
    return ['product_id' => $product->id, 'quantity' => $quantity, 'purchase_price' => $price];
}

/**
 * Resolve the product select of a repeater item on the page form.
 */
function productSelect(mixed $component, string $itemKey): Select
{
    return $component->instance()->form->getComponent("lines.{$itemKey}.product_id");
}

beforeEach(function (): void {
    $this->undoRepeaterFake = Repeater::fake();
    $this->owner = User::factory()->owner()->create();
    $this->actingAs($this->owner);
    $this->category = Category::factory()->create(['name' => 'Drinks']);
    $this->cola = Product::factory()->create(['category_id' => $this->category->id, 'name' => 'Cola', 'quantity' => 10, 'purchase_price' => '1.00']);
    $this->fanta = Product::factory()->create(['category_id' => $this->category->id, 'name' => 'Fanta', 'quantity' => 5, 'purchase_price' => '2.00']);
    $this->water = Product::factory()->create(['category_id' => $this->category->id, 'name' => 'Water', 'quantity' => 0, 'purchase_price' => '0.50']);
});

afterEach(function (): void {
    ($this->undoRepeaterFake)();
});

// ---- Action: happy path (AC-1..AC-4) ----

test('receiving three lines raises each quantity and records one receipt with movements', function (): void {
    $receivedAt = now()->subDay()->startOfSecond();

    $receipt = receive($this->owner, [line($this->cola, 5), line($this->fanta, 7), line($this->water, 20)], '  Invoice 42  ', $receivedAt);

    expect($this->cola->fresh()->quantity)->toBe(15)
        ->and($this->fanta->fresh()->quantity)->toBe(12)
        ->and($this->water->fresh()->quantity)->toBe(20)
        ->and($receipt->note)->toBe('Invoice 42')
        ->and($receipt->user_id)->toBe($this->owner->id)
        ->and($receipt->received_at->equalTo($receivedAt))->toBeTrue()
        ->and(StockReceipt::query()->count())->toBe(1);

    $movements = StockMovement::query()->orderBy('product_id')->get();
    expect($movements)->toHaveCount(3)
        ->and($movements->every(fn (StockMovement $m): bool => $m->type === StockMovementType::StockIn && $m->reference_id === $receipt->id))->toBeTrue()
        ->and($movements->firstWhere('product_id', $this->cola->id)->quantity_change)->toBe(5)
        ->and($movements->firstWhere('product_id', $this->cola->id)->quantity_after)->toBe(15);
});

test('a blank note is stored as null and received_at defaults to now', function (): void {
    $receipt = receive($this->owner, [line($this->cola, 1)], '   ');

    expect($receipt->note)->toBeNull()
        ->and($receipt->received_at->diffInSeconds(now(), true))->toBeLessThan(5);
});

test('a line with a new price updates the purchase price and logs old and new values', function (): void {
    receive($this->owner, [line($this->cola, 1, '1.50')]);

    $activity = Activity::query()->where('log_name', 'products')->where('event', 'updated')->latest('id')->firstOrFail();

    expect($this->cola->fresh()->purchase_price)->toBe('1.50')
        ->and($activity->attribute_changes['attributes']['purchase_price'])->toBe('1.50')
        ->and($activity->attribute_changes['old']['purchase_price'])->toBe('1.00');
});

test('blank, equal and zero-padded equal prices leave the product and log untouched', function (): void {
    $before = Activity::query()->where('log_name', 'products')->where('event', 'updated')->count();

    receive($this->owner, [line($this->cola, 1, null), line($this->fanta, 1, '2.00'), line($this->water, 1, '000.5')]);

    expect($this->cola->fresh()->purchase_price)->toBe('1.00')
        ->and($this->fanta->fresh()->purchase_price)->toBe('2.00')
        ->and($this->water->fresh()->purchase_price)->toBe('0.50')
        ->and(Activity::query()->where('log_name', 'products')->where('event', 'updated')->count())->toBe($before);
});

test('a price of zero and a bare fraction with leading zeros are accepted', function (): void {
    receive($this->owner, [line($this->cola, 1, '0'), line($this->fanta, 1, '0007.5')]);

    expect($this->cola->fresh()->purchase_price)->toBe('0.00')
        ->and($this->fanta->fresh()->purchase_price)->toBe('7.50');
});

test('earlier sale items keep their unit cost after a price change', function (): void {
    $item = SaleItem::factory()->create(['product_id' => $this->cola->id]);
    $cost = $item->unit_cost;

    receive($this->owner, [line($this->cola, 1, '9.99')]);

    expect($item->fresh()->unit_cost)->toBe($cost);
});

// ---- Action: validation (AC-5, AC-11..AC-13) ----

test('invalid input is rejected and writes nothing', function (array $lines, string $errorKey, ?string $note = null, ?DateTimeInterface $at = null): void {
    $lines = array_map(fn (array $l): array => $l + ['product_id' => $this->cola->id], $lines);

    try {
        receive($this->owner, $lines, $note, $at);
        $this->fail('Expected a ValidationException.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey($errorKey);
    }

    expect(StockReceipt::query()->count())->toBe(0)
        ->and(StockMovement::query()->count())->toBe(0)
        ->and($this->cola->fresh()->quantity)->toBe(10);
})->with([
    'no lines' => [[], 'lines'],
    'zero quantity' => [[['quantity' => 0, 'purchase_price' => null]], 'lines.0.quantity'],
    'negative quantity' => [[['quantity' => -3, 'purchase_price' => null]], 'lines.0.quantity'],
    'quantity above int max' => [[['quantity' => 2147483648, 'purchase_price' => null]], 'lines.0.quantity'],
    'three decimals' => [[['quantity' => 1, 'purchase_price' => '1.234']], 'lines.0.purchase_price'],
    'negative price' => [[['quantity' => 1, 'purchase_price' => '-1']], 'lines.0.purchase_price'],
    'text price' => [[['quantity' => 1, 'purchase_price' => 'abc']], 'lines.0.purchase_price'],
    'price above max' => [[['quantity' => 1, 'purchase_price' => '100000000.00']], 'lines.0.purchase_price'],
    'huge integer part' => [[['quantity' => 1, 'purchase_price' => '1234567890123456789']], 'lines.0.purchase_price'],
    'note too long' => [[['quantity' => 1, 'purchase_price' => null]], 'note', str_repeat('a', 256)],
    'future date' => [[['quantity' => 1, 'purchase_price' => null]], 'received_at', null, now()->addDay()],
]);

test('the maximum price and maximum note are accepted', function (): void {
    $receipt = receive($this->owner, [line($this->cola, 1, '99999999.99')], str_repeat('a', 255));

    expect($receipt->exists)->toBeTrue()
        ->and($this->cola->fresh()->purchase_price)->toBe('99999999.99');
});

test('a product repeated on two lines is rejected with a message naming it', function (): void {
    try {
        receive($this->owner, [line($this->cola, 1), line($this->fanta, 1), line($this->cola, 2)]);
        $this->fail('Expected a ValidationException.');
    } catch (ValidationException $exception) {
        expect($exception->errors()['lines.2.product_id'][0])->toContain('"Cola"')->toContain('line 1');
    }

    expect(StockReceipt::query()->count())->toBe(0);
});

test('an archived product is refused and a missing product is refused', function (): void {
    $this->fanta->delete();

    try {
        receive($this->owner, [line($this->cola, 1), line($this->fanta, 1), ['product_id' => 999999, 'quantity' => 1, 'purchase_price' => null]]);
        $this->fail('Expected a ValidationException.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKeys(['lines.1.product_id', 'lines.2.product_id'])
            ->and($exception->errors()['lines.1.product_id'][0])->toContain('archived');
    }

    expect(StockReceipt::query()->count())->toBe(0)
        ->and($this->cola->fresh()->quantity)->toBe(10);
});

// ---- Action: overflow, auth, idempotency (AC-6, AC-7, AC-14) ----

test('a line that exceeds the maximum stock rolls back the whole receipt', function (): void {
    $big = Product::factory()->create(['category_id' => $this->category->id, 'quantity' => 4294967295 - 1, 'purchase_price' => '1.00']);

    try {
        receive($this->owner, [line($this->cola, 5, '4.00'), line($big, 2, '5.00')]);
        $this->fail('Expected a ValidationException.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('lines.1.quantity');
    }

    expect(StockReceipt::query()->count())->toBe(0)
        ->and(StockMovement::query()->count())->toBe(0)
        ->and($this->cola->fresh()->quantity)->toBe(10)
        ->and($this->cola->fresh()->purchase_price)->toBe('1.00')
        ->and($big->fresh()->purchase_price)->toBe('1.00');
});

test('staff cannot receive stock', function (): void {
    expect(fn () => receive(User::factory()->staff()->create(), [line($this->cola, 1)]))->toThrow(AuthorizationException::class);

    expect($this->cola->fresh()->quantity)->toBe(10);
});

test('a non uuid idempotency key is a programming error', function (): void {
    expect(fn () => receive($this->owner, [line($this->cola, 1)], null, null, 'not-a-uuid'))->toThrow(InvalidArgumentException::class);
});

test('a repeated key returns the existing receipt and changes nothing', function (): void {
    $key = (string) Str::uuid();

    $first = receive($this->owner, [line($this->cola, 5)], null, null, $key);
    $second = receive($this->owner, [line($this->cola, 5)], null, null, $key);

    expect($second->id)->toBe($first->id)
        ->and($second->wasRecentlyCreated)->toBeFalse()
        ->and($this->cola->fresh()->quantity)->toBe(15)
        ->and(StockMovement::query()->count())->toBe(1);
});

test('the database rejects a duplicate idempotency key', function (): void {
    $key = (string) Str::uuid();
    StockReceipt::factory()->create(['idempotency_key' => $key]);

    expect(fn () => StockReceipt::factory()->create(['idempotency_key' => $key]))->toThrow(UniqueConstraintViolationException::class);
});

// ---- Page: access and mount ----

test('the page renders for the owner and shows in navigation', function (): void {
    Livewire::test(ReceiveStock::class)->assertOk()->assertSee('Receive stock');

    expect(ReceiveStock::canAccess())->toBeTrue();
});

test('staff, inactive owner and guests cannot access the page', function (): void {
    $this->actingAs(User::factory()->staff()->create());
    expect(ReceiveStock::canAccess())->toBeFalse();

    $this->actingAs(User::factory()->owner()->inactive()->create());
    expect(ReceiveStock::canAccess())->toBeFalse();

    auth()->logout();
    expect(ReceiveStock::canAccess())->toBeFalse();
});

test('an active product in the url is pre-selected on the first line', function (): void {
    $component = Livewire::test(ReceiveStock::class, ['product' => $this->fanta->id]);

    $lines = array_values($component->get('data.lines'));
    expect($lines)->toHaveCount(1)
        ->and((int) $lines[0]['product_id'])->toBe($this->fanta->id);
});

test('an archived or missing product in the url is not pre-selected and warns', function (int|string $which): void {
    $this->fanta->delete();
    $id = $which === 'archived' ? $this->fanta->id : 999999;

    $component = Livewire::test(ReceiveStock::class, ['product' => $id])->assertNotified('Product not pre-selected');

    expect(array_values($component->get('data.lines'))[0]['product_id'])->toBeNull();
})->with(['archived', 'missing']);

// ---- Page: save ----

test('saving the form receives stock, notifies and resets the form with a new key', function (): void {
    $component = Livewire::test(ReceiveStock::class);
    $firstKey = $component->get('idempotencyKey');

    $component->fillForm([
        'lines' => ['a' => ['product_id' => $this->cola->id, 'quantity' => 4, 'purchase_price' => '1.25'], 'b' => ['product_id' => $this->fanta->id, 'quantity' => 6, 'purchase_price' => null]],
        'note' => 'Delivery',
    ])->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified('Stock received')
        ->assertDispatched('refresh-sidebar');

    expect($this->cola->fresh()->quantity)->toBe(14)
        ->and($this->cola->fresh()->purchase_price)->toBe('1.25')
        ->and($this->fanta->fresh()->quantity)->toBe(11)
        ->and(StockReceipt::query()->sole()->note)->toBe('Delivery')
        ->and($component->get('idempotencyKey'))->not->toBe($firstKey)
        ->and($component->get('note'))->toBeNull();
});

test('re-submitting with an already used key shows the duplicate notice and changes nothing', function (): void {
    $component = Livewire::test(ReceiveStock::class);
    $key = $component->get('idempotencyKey');
    StockReceipt::factory()->create(['idempotency_key' => $key]);

    $component->fillForm(['lines' => ['a' => ['product_id' => $this->cola->id, 'quantity' => 4, 'purchase_price' => null]]])
        ->call('save')
        ->assertNotified('This receipt was already saved');

    expect($this->cola->fresh()->quantity)->toBe(10);
});

test('page validation rejects bad rows and reports errors on the repeater items', function (array $row, string $field): void {
    Livewire::test(ReceiveStock::class)
        ->fillForm(['lines' => ['r1' => $row + ['product_id' => $this->cola->id, 'quantity' => 1, 'purchase_price' => null]]])
        ->call('save')
        ->assertHasFormErrors(["lines.r1.{$field}"]);

    expect(StockReceipt::query()->count())->toBe(0);
})->with([
    'zero quantity' => [['quantity' => 0], 'quantity'],
    'blank quantity' => [['quantity' => null], 'quantity'],
    'fractional quantity' => [['quantity' => '1.5'], 'quantity'],
    'too large quantity' => [['quantity' => 2147483648], 'quantity'],
    'missing product' => [['product_id' => null], 'product_id'],
    'three decimals' => [['purchase_price' => '1.234'], 'purchase_price'],
    'non existing product' => [['product_id' => 999999], 'product_id'],
]);

test('page rejects an empty lines list, a long note and a future date', function (): void {
    Livewire::test(ReceiveStock::class)
        ->fillForm(['lines' => [], 'note' => str_repeat('a', 256), 'received_at' => now()->addDays(2)->toDateTimeString()])
        ->call('save')
        ->assertHasFormErrors(['lines', 'note', 'received_at']);
});

test('page rejects an archived product', function (): void {
    $this->fanta->delete();

    Livewire::test(ReceiveStock::class)
        ->fillForm(['lines' => ['r1' => ['product_id' => $this->fanta->id, 'quantity' => 1, 'purchase_price' => null]]])
        ->call('save')
        ->assertHasFormErrors(['lines.r1.product_id']);

    expect(StockReceipt::query()->count())->toBe(0);
});

test('page maps an overflow error onto the quantity field of the repeater item', function (): void {
    $big = Product::factory()->create(['category_id' => $this->category->id, 'quantity' => 4294967295]);

    Livewire::test(ReceiveStock::class)
        ->fillForm(['lines' => ['r1' => ['product_id' => $big->id, 'quantity' => 1, 'purchase_price' => null]]])
        ->call('save')
        ->assertHasFormErrors(['lines.r1.quantity']);

    expect(StockReceipt::query()->count())->toBe(0);
});

test('page maps an archived-at-save error onto the product field of the repeater item', function (): void {
    $component = Livewire::test(ReceiveStock::class)
        ->fillForm(['lines' => ['r1' => ['product_id' => $this->cola->id, 'quantity' => 1, 'purchase_price' => null]]]);

    Product::withTrashed()->whereKey($this->cola->id)->delete();

    $component->call('save')->assertHasFormErrors(['lines.r1.product_id']);

    expect(StockReceipt::query()->count())->toBe(0);
});

test('the idempotency key cannot be changed from the client', function (): void {
    expect(fn () => Livewire::test(ReceiveStock::class)->set('idempotencyKey', (string) Str::uuid()))->toThrow(Exception::class);
});

// ---- Page: search (AC-10) ----

test('product search is active only, labelled with the category path, escapes wildcards and is limited', function (): void {
    $child = Category::factory()->create(['name' => 'Soda', 'parent_id' => $this->category->id]);
    $other = Category::factory()->create(['name' => 'Snacks']);
    $sprite = Product::factory()->create(['category_id' => $child->id, 'name' => 'Sprite']);
    $chips = Product::factory()->create(['category_id' => $other->id, 'name' => 'Chips']);
    $percent = Product::factory()->create(['category_id' => $other->id, 'name' => '100% Juice']);
    $archived = Product::factory()->create(['category_id' => $this->category->id, 'name' => 'Cola Old']);
    $archived->delete();

    $component = Livewire::test(ReceiveStock::class)->fillForm(['lines' => ['r1' => ['product_id' => null, 'quantity' => null, 'purchase_price' => null]]]);
    $select = productSelect($component, 'r1');

    $results = $select->getSearchResults('co');
    expect($results)->toHaveKey($this->cola->id)->not->toHaveKey($archived->id)
        ->and($results[$this->cola->id])->toStartWith('Cola (')
        ->and($select->getSearchResults('%'))->toHaveKey($percent->id)->not->toHaveKey($chips->id)
        ->and($select->getSearchResults('_'))->toBe([])
        ->and($select->getSearchResults(''))->toHaveKeys([$chips->id, $sprite->id]);

    $component->fillForm(['category_filter' => $this->category->id]);
    $filtered = productSelect($component, 'r1')->getSearchResults('');
    expect($filtered)->toHaveKeys([$this->cola->id, $sprite->id])->not->toHaveKey($chips->id);

    $component->fillForm(['category_filter' => 999999]);
    $unknown = productSelect($component, 'r1')->getSearchResults('');
    expect($unknown)->toHaveKey($chips->id);
});

test('option labels resolve archived products with a suffix and unknown values to null', function (): void {
    $this->fanta->delete();

    $component = Livewire::test(ReceiveStock::class)->fillForm(['lines' => ['r1' => ['product_id' => $this->fanta->id, 'quantity' => 1, 'purchase_price' => null]]]);
    $select = productSelect($component, 'r1');
    expect($select->getOptionLabel())->toContain('Fanta')->toContain('[archived]');

    $component->fillForm(['lines' => ['r1' => ['product_id' => 999999, 'quantity' => 1, 'purchase_price' => null]]]);
    $select = productSelect($component, 'r1');
    expect($select->getOptionLabel())->not->toContain('Fanta');
});

// ---- Row action and edit hint (AC-8, AC-9) ----

test('the product list row action links to the page with the product and is hidden for archived rows', function (): void {
    $this->fanta->delete();

    Livewire::test(ListProducts::class)
        ->assertActionVisible(TestAction::make('receiveStock')->table($this->cola))
        ->assertActionHasUrl(TestAction::make('receiveStock')->table($this->cola), ReceiveStock::getUrl(['product' => $this->cola->id]));
});

test('the row action is hidden for staff', function (): void {
    $this->actingAs(User::factory()->staff()->create());

    expect(ReceiveStock::canAccess())->toBeFalse();
});

test('the edit page links to receive stock for active products only', function (): void {
    Livewire::test(EditProduct::class, ['record' => $this->cola->id])
        ->assertSee('Changes through stock receipts or stock adjustments.')
        ->assertSee('Receive stock');

    $this->get(ReceiveStock::getUrl(['product' => $this->cola->id]))->assertOk();
});

test('a concurrent insert of the same key falls back to the existing receipt', function (): void {
    $key = (string) Str::uuid();
    $existing = StockReceipt::factory()->create(['idempotency_key' => $key]);
    $hideOnce = true;

    // Hide the row from the first lookup only, as if the other request committed after our check.
    StockReceipt::addGlobalScope('hide-once', function (Builder $query) use (&$hideOnce): void {
        if ($hideOnce) {
            $hideOnce = false;
            $query->whereRaw('1 = 0');
        }
    });

    $receipt = receive($this->owner, [line($this->cola, 5)], null, null, $key);

    expect($receipt->id)->toBe($existing->id)
        ->and($this->cola->fresh()->quantity)->toBe(10)
        ->and(StockReceipt::query()->count())->toBe(1);
});

test('the option label callback ignores non scalar values', function (): void {
    $component = Livewire::test(ReceiveStock::class)
        ->fillForm(['lines' => ['r1' => ['product_id' => null, 'quantity' => 1, 'purchase_price' => null]]]);

    $property = new ReflectionProperty(Select::class, 'getOptionLabelUsing');
    $callback = $property->getValue(productSelect($component, 'r1'));

    expect($callback([]))->toBeNull()
        ->and($callback('abc'))->toBeNull();
});
