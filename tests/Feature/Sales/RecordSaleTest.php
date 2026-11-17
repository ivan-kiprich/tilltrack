<?php

declare(strict_types=1);

use App\Actions\Sales\RecordSale;
use App\Enums\SaleStatus;
use App\Enums\StockMovementType;
use App\Exceptions\InsufficientStockException;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

function recordSale(User $actor, array $lines, ?string $key = null): Sale
{
    return app(RecordSale::class)->handle($actor, $lines, $key ?? (string) Str::uuid());
}

function assertNothingWritten(): void
{
    expect(Sale::query()->count())->toBe(0)
        ->and(SaleItem::query()->count())->toBe(0)
        ->and(StockMovement::query()->count())->toBe(0);
}

function validationErrors(Closure $callback): array
{
    try {
        $callback();
    } catch (ValidationException $exception) {
        return $exception->errors();
    }

    test()->fail('Expected ValidationException.');
}

beforeEach(function (): void {
    $this->staff = User::factory()->staff()->create();
    $this->a = Product::factory()->create(['name' => 'Alpha', 'selling_price' => '12.50', 'purchase_price' => '8.00', 'quantity' => 10]);
    $this->b = Product::factory()->create(['name' => 'Beta', 'selling_price' => '3.99', 'purchase_price' => '1.20', 'quantity' => 5]);
});

test('a multi-line sale stores the sale, items, snapshots and totals', function (): void {
    $sale = recordSale($this->staff, [
        ['product_id' => $this->a->id, 'quantity' => 2],
        ['product_id' => $this->b->id, 'quantity' => 3],
    ]);

    expect($sale->total_amount)->toBe('36.97')
        ->and($sale->total_cost)->toBe('19.60')
        ->and($sale->status)->toBe(SaleStatus::Completed)
        ->and($sale->number)->toBe('S-'.str_pad((string) $sale->id, 6, '0', STR_PAD_LEFT))
        ->and($sale->user_id)->toBe($this->staff->id)
        ->and($sale->wasRecentlyCreated)->toBeTrue()
        ->and($sale->items)->toHaveCount(2);

    $item = $sale->items->firstWhere('product_id', $this->b->id);
    expect($item->product_name)->toBe('Beta')
        ->and($item->quantity)->toBe(3)
        ->and($item->unit_price)->toBe('3.99')
        ->and($item->unit_cost)->toBe('1.20')
        ->and($item->line_total)->toBe('11.97')
        ->and($item->line_cost)->toBe('3.60');
});

test('stock decreases and a sale movement references the sale', function (): void {
    $sale = recordSale($this->staff, [
        ['product_id' => $this->a->id, 'quantity' => 2],
        ['product_id' => $this->b->id, 'quantity' => 3],
    ]);

    expect($this->a->fresh()->quantity)->toBe(8)
        ->and($this->b->fresh()->quantity)->toBe(2);

    $movement = StockMovement::query()->where('product_id', $this->b->id)->sole();
    expect($movement->type)->toBe(StockMovementType::Sale)
        ->and($movement->quantity_change)->toBe(-3)
        ->and($movement->quantity_after)->toBe(2)
        ->and($movement->user_id)->toBe($this->staff->id)
        ->and($movement->reference->is($sale))->toBeTrue()
        ->and(StockMovement::query()->count())->toBe(2);
});

test('snapshots survive a later price edit', function (): void {
    $sale = recordSale($this->staff, [['product_id' => $this->a->id, 'quantity' => 1]]);

    $this->a->forceFill(['selling_price' => '99.00', 'purchase_price' => '50.00', 'name' => 'Renamed'])->save();

    $item = $sale->items()->sole();
    expect($item->unit_price)->toBe('12.50')
        ->and($item->unit_cost)->toBe('8.00')
        ->and($item->product_name)->toBe('Alpha');
});

test('a short line fails the whole sale and changes nothing', function (): void {
    $this->b->forceFill(['quantity' => 1])->save();

    try {
        recordSale($this->staff, [
            ['product_id' => $this->a->id, 'quantity' => 2],
            ['product_id' => $this->b->id, 'quantity' => 3],
        ]);
        $this->fail('Expected InsufficientStockException.');
    } catch (InsufficientStockException $exception) {
        expect($exception->product->is($this->b))->toBeTrue()
            ->and($exception->requestedChange)->toBe(-3)
            ->and($exception->availableQuantity)->toBe(1);
    }

    assertNothingWritten();
    expect($this->a->fresh()->quantity)->toBe(10)
        ->and($this->b->fresh()->quantity)->toBe(1);
});

test('with several short lines the lowest product id is reported', function (): void {
    $this->a->forceFill(['quantity' => 1])->save();
    $this->b->forceFill(['quantity' => 1])->save();

    try {
        recordSale($this->staff, [
            ['product_id' => $this->b->id, 'quantity' => 4],
            ['product_id' => $this->a->id, 'quantity' => 4],
        ]);
        $this->fail('Expected InsufficientStockException.');
    } catch (InsufficientStockException $exception) {
        expect($exception->product->is($this->a))->toBeTrue();
    }

    assertNothingWritten();
});

test('an archived product cannot be sold, alone or mixed', function (): void {
    $this->b->delete();

    $errors = validationErrors(fn () => recordSale($this->staff, [['product_id' => $this->b->id, 'quantity' => 1]]));
    expect($errors)->toHaveKey('lines.0.product_id')
        ->and($errors['lines.0.product_id'][0])->toContain('Beta');

    $errors = validationErrors(fn () => recordSale($this->staff, [
        ['product_id' => $this->a->id, 'quantity' => 1],
        ['product_id' => $this->b->id, 'quantity' => 1],
    ]));
    expect($errors)->toHaveKey('lines.1.product_id')->not->toHaveKey('lines.0.product_id');

    assertNothingWritten();
    expect($this->a->fresh()->quantity)->toBe(10);
});

test('a missing product is refused', function (): void {
    $errors = validationErrors(fn () => recordSale($this->staff, [['product_id' => 999999, 'quantity' => 1]]));

    expect($errors['lines.0.product_id'][0])->toContain('no longer exists');
    assertNothingWritten();
});

test('the same key twice creates exactly one sale', function (): void {
    $key = (string) Str::uuid();
    $lines = [['product_id' => $this->a->id, 'quantity' => 4]];

    $first = recordSale($this->staff, $lines, $key);
    $second = recordSale($this->staff, $lines, $key);

    expect($second->is($first))->toBeTrue()
        ->and($second->wasRecentlyCreated)->toBeFalse()
        ->and(Sale::query()->count())->toBe(1)
        ->and(StockMovement::query()->count())->toBe(1)
        ->and($this->a->fresh()->quantity)->toBe(6);
});

test('a replay after the last unit was sold returns the sale without error', function (): void {
    $this->b->forceFill(['quantity' => 1])->save();
    $key = (string) Str::uuid();

    $first = recordSale($this->staff, [['product_id' => $this->b->id, 'quantity' => 1]], $key);
    $same = recordSale($this->staff, [['product_id' => $this->b->id, 'quantity' => 1]], $key);
    $different = recordSale($this->staff, [['product_id' => $this->a->id, 'quantity' => 9]], $key);

    expect($same->is($first))->toBeTrue()
        ->and($different->is($first))->toBeTrue()
        ->and(Sale::query()->count())->toBe(1)
        ->and($this->a->fresh()->quantity)->toBe(10);
});

test('a replay after the product was archived returns the original sale', function (): void {
    $key = (string) Str::uuid();
    $first = recordSale($this->staff, [['product_id' => $this->a->id, 'quantity' => 1]], $key);
    $this->a->delete();

    expect(recordSale($this->staff, [['product_id' => $this->a->id, 'quantity' => 1]], $key)->is($first))->toBeTrue();
});

test('a key used by a different actor returns the existing sale', function (): void {
    $key = (string) Str::uuid();
    $first = recordSale($this->staff, [['product_id' => $this->a->id, 'quantity' => 1]], $key);

    $other = recordSale(User::factory()->owner()->create(), [['product_id' => $this->a->id, 'quantity' => 1]], $key);

    expect($other->is($first))->toBeTrue()
        ->and($other->user_id)->toBe($this->staff->id)
        ->and(Sale::query()->count())->toBe(1);
});

test('a sale pre-inserted with the key is returned with no writes', function (): void {
    $existing = Sale::factory()->create();

    $sale = recordSale($this->staff, [['product_id' => $this->a->id, 'quantity' => 1]], $existing->idempotency_key);

    expect($sale->is($existing))->toBeTrue()
        ->and(StockMovement::query()->count())->toBe(0)
        ->and(SaleItem::query()->count())->toBe(0)
        ->and($this->a->fresh()->quantity)->toBe(10);
});

test('input validation rejects bad lines', function (array $lines, string $key): void {
    $lines = array_map(function (array $line): array {
        $line['product_id'] = $line['product_id'] === 'a' ? $this->a->id : $this->b->id;

        return $line;
    }, $lines);

    expect(validationErrors(fn () => recordSale($this->staff, $lines)))->toHaveKey($key);
    assertNothingWritten();
})->with([
    'quantity zero' => [[['product_id' => 'a', 'quantity' => 0]], 'lines.0.quantity'],
    'negative quantity' => [[['product_id' => 'a', 'quantity' => -1]], 'lines.0.quantity'],
    'quantity too large' => [[['product_id' => 'a', 'quantity' => 2147483648]], 'lines.0.quantity'],
    'duplicate product' => [[['product_id' => 'a', 'quantity' => 1], ['product_id' => 'a', 'quantity' => 1]], 'lines.1.product_id'],
]);

test('empty lines are refused', function (): void {
    expect(validationErrors(fn () => recordSale($this->staff, [])))->toHaveKey('lines');
});

test('a non-uuid key is refused', function (): void {
    expect(fn () => recordSale($this->staff, [['product_id' => $this->a->id, 'quantity' => 1]], 'nope'))
        ->toThrow(InvalidArgumentException::class);
});

test('a line amount above the limit is refused', function (): void {
    $big = Product::factory()->create(['selling_price' => '99999999.99', 'purchase_price' => '1.00', 'quantity' => 100]);

    $errors = validationErrors(fn () => recordSale($this->staff, [['product_id' => $big->id, 'quantity' => 2]]));

    expect($errors)->toHaveKey('lines.0.quantity');
    assertNothingWritten();
    expect($big->fresh()->quantity)->toBe(100);
});

test('a sale total above the limit is refused', function (): void {
    $p1 = Product::factory()->create(['selling_price' => '60000000.00', 'quantity' => 5]);
    $p2 = Product::factory()->create(['selling_price' => '60000000.00', 'quantity' => 5]);

    $errors = validationErrors(fn () => recordSale($this->staff, [
        ['product_id' => $p1->id, 'quantity' => 1],
        ['product_id' => $p2->id, 'quantity' => 1],
    ]));

    expect($errors)->toHaveKey('lines');
    assertNothingWritten();
});

test('client supplied prices are ignored', function (): void {
    $sale = recordSale($this->staff, [['product_id' => $this->a->id, 'quantity' => 1, 'unit_price' => '0.01']]);

    expect($sale->total_amount)->toBe('12.50');
});

test('zero price and price below cost are allowed', function (): void {
    $free = Product::factory()->create(['selling_price' => '0.00', 'purchase_price' => '2.00', 'quantity' => 3]);

    $sale = recordSale($this->staff, [['product_id' => $free->id, 'quantity' => 3]]);

    expect($sale->total_amount)->toBe('0.00')
        ->and($sale->total_cost)->toBe('6.00')
        ->and($sale->profit)->toBe('-6.00');
});

test('staff and owner may sell but a user without a role may not', function (): void {
    expect(recordSale(User::factory()->owner()->create(), [['product_id' => $this->a->id, 'quantity' => 1]]))->toBeInstanceOf(Sale::class);

    expect(fn () => recordSale(User::factory()->create(), [['product_id' => $this->a->id, 'quantity' => 1]]))
        ->toThrow(AuthorizationException::class);
});

test('a unique violation that is not the idempotency key is rethrown and writes nothing', function (): void {
    Sale::creating(function (): void {
        throw new UniqueConstraintViolationException('sqlite', 'insert into sales', [], new Exception('duplicate'));
    });

    expect(fn () => recordSale($this->staff, [['product_id' => $this->a->id, 'quantity' => 1]]))
        ->toThrow(UniqueConstraintViolationException::class);
    assertNothingWritten();
});
