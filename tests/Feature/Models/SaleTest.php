<?php

declare(strict_types=1);

use App\Enums\SaleStatus;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleRefund;
use App\Models\SaleRefundItem;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;

/**
 * @return array<string, array<string, mixed>>
 */
function columnsOf(string $table): array
{
    return collect(Schema::getColumns($table))->keyBy('name')->all();
}

/**
 * @param  list<string>  $columns
 */
function hasIndexOn(string $table, array $columns, bool $unique = false): bool
{
    return collect(Schema::getIndexes($table))->contains(
        fn (array $index): bool => $index['columns'] === $columns && (! $unique || $index['unique']),
    );
}

/**
 * @return array<string, string>
 */
function onDeleteOf(string $table): array
{
    return collect(Schema::getForeignKeys($table))
        ->mapWithKeys(fn (array $fk): array => [$fk['columns'][0] => mb_strtolower($fk['on_delete'])])
        ->sortKeys()
        ->all();
}

test('the sales tables have the expected columns and nullability', function (): void {
    expect(Schema::getColumnListing('sales'))->toEqualCanonicalizing([
        'id', 'number', 'user_id', 'status', 'total_amount', 'total_cost', 'sold_at',
        'idempotency_key', 'voided_at', 'voided_by', 'void_reason', 'created_at', 'updated_at',
    ])
        ->and(Schema::getColumnListing('sale_items'))->toEqualCanonicalizing([
            'id', 'sale_id', 'product_id', 'product_name', 'quantity', 'unit_price', 'unit_cost',
            'line_total', 'line_cost', 'refunded_quantity', 'created_at', 'updated_at',
        ])
        ->and(Schema::getColumnListing('sale_refunds'))->toEqualCanonicalizing([
            'id', 'sale_id', 'user_id', 'reason', 'amount', 'cost_amount', 'refunded_at', 'created_at', 'updated_at',
        ])
        ->and(Schema::getColumnListing('sale_refund_items'))->toEqualCanonicalizing([
            'id', 'sale_refund_id', 'sale_item_id', 'quantity', 'amount', 'cost_amount',
            'returned_to_stock', 'created_at', 'updated_at',
        ]);

    $sales = columnsOf('sales');

    foreach (['number', 'voided_at', 'voided_by', 'void_reason'] as $nullable) {
        expect($sales[$nullable]['nullable'])->toBeTrue();
    }

    foreach (['user_id', 'status', 'total_amount', 'total_cost', 'sold_at', 'idempotency_key'] as $required) {
        expect($sales[$required]['nullable'])->toBeFalse();
    }
});

test('the sales tables have the expected indexes', function (): void {
    expect(hasIndexOn('sales', ['number'], unique: true))->toBeTrue()
        ->and(hasIndexOn('sales', ['idempotency_key'], unique: true))->toBeTrue();

    foreach ([
        'sales' => ['user_id', 'status', 'sold_at', 'voided_by'],
        'sale_items' => ['sale_id', 'product_id'],
        'sale_refunds' => ['sale_id', 'user_id', 'refunded_at'],
        'sale_refund_items' => ['sale_refund_id', 'sale_item_id'],
    ] as $table => $columns) {
        foreach ($columns as $column) {
            expect(hasIndexOn($table, [$column]))->toBeTrue("Missing index on {$table}.{$column}");
        }
    }
});

test('foreign keys use the expected on delete actions', function (): void {
    expect(onDeleteOf('sales'))->toBe(['user_id' => 'restrict', 'voided_by' => 'set null'])
        ->and(onDeleteOf('sale_items'))->toBe(['product_id' => 'restrict', 'sale_id' => 'cascade'])
        ->and(onDeleteOf('sale_refunds'))->toBe(['sale_id' => 'restrict', 'user_id' => 'restrict'])
        ->and(onDeleteOf('sale_refund_items'))->toBe(['sale_item_id' => 'restrict', 'sale_refund_id' => 'cascade']);
});

test('a sale gets its number after insert, including factory sales', function (): void {
    $sale = Sale::factory()->create();

    expect($sale->number)->toBe('S-'.str_pad((string) $sale->id, 6, '0', STR_PAD_LEFT))
        ->and($sale->refresh()->number)->toBe('S-'.str_pad((string) $sale->id, 6, '0', STR_PAD_LEFT))
        ->and(Sale::factory()->create()->number)->not->toBe($sale->number);
});

test('the number cannot be mass assigned', function (): void {
    $sale = Sale::factory()->make();
    $sale->fill(['number' => 'S-999999']);

    expect($sale->number)->toBeNull();
});

test('casts and defaults read back exactly', function (): void {
    $sale = Sale::query()->create([
        'user_id' => User::factory()->create()->id,
        'total_amount' => '10.5',
        'total_cost' => '4',
        'sold_at' => now(),
        'idempotency_key' => fake()->uuid(),
    ])->refresh();

    expect($sale->status)->toBe(SaleStatus::Completed)
        ->and($sale->total_amount)->toBe('10.50')
        ->and($sale->total_cost)->toBe('4.00')
        ->and($sale->voided_at)->toBeNull();
});

test('withItems sets totals to the exact sums of the lines', function (): void {
    $sale = Sale::factory()->withItems(3)->create()->refresh();
    $items = $sale->items;

    expect($items)->toHaveCount(3);

    foreach ($items as $item) {
        expect($item->line_total)->toBe(number_format((float) $item->unit_price * $item->quantity, 2, '.', ''));
    }

    expect($sale->total_amount)->toBe(number_format((float) $items->sum('line_total'), 2, '.', ''))
        ->and($sale->total_cost)->toBe(number_format((float) $items->sum('line_cost'), 2, '.', ''));
});

test('withItems rejects a count below one', function (): void {
    expect(fn () => Sale::factory()->withItems(0))->toThrow(InvalidArgumentException::class);
});

test('profit is total minus cost minus net refunds', function (): void {
    $sale = Sale::factory()->create(['total_amount' => '100.10', 'total_cost' => '60.05']);

    expect($sale->profit)->toBe('40.05');

    $sale->unsetRelation('refunds');
    SaleRefund::factory()->create(['sale_id' => $sale->id, 'amount' => '20.00', 'cost_amount' => '12.00']);

    expect($sale->unsetRelation('refunds')->profit)->toBe('32.05');

    SaleRefund::factory()->create(['sale_id' => $sale->id, 'amount' => '30.00', 'cost_amount' => '18.00']);

    expect($sale->unsetRelation('refunds')->profit)->toBe('20.05');
});

test('profit can be negative', function (): void {
    $sale = Sale::factory()->create(['total_amount' => '10.00', 'total_cost' => '9.00']);
    SaleRefund::factory()->create(['sale_id' => $sale->id, 'amount' => '10.00', 'cost_amount' => '0.00']);

    expect($sale->profit)->toBe('-9.00');
});

test('countable excludes voided sales only', function (): void {
    $completed = Sale::factory()->create();
    $partial = Sale::factory()->create(['status' => SaleStatus::PartiallyRefunded]);
    $refunded = Sale::factory()->create(['status' => SaleStatus::Refunded]);
    $voided = Sale::factory()->voided()->create();

    $ids = Sale::query()->countable()->pluck('id');

    expect($ids)->toContain($completed->id, $partial->id, $refunded->id)
        ->and($ids)->not->toContain($voided->id);
});

test('the voided and soldAt states set their fields', function (): void {
    $when = now()->subDays(3)->startOfSecond();
    $voided = Sale::factory()->voided()->soldAt($when)->create()->refresh();

    expect($voided->status)->toBe(SaleStatus::Voided)
        ->and($voided->voided_at)->not->toBeNull()
        ->and($voided->voidedBy)->toBeInstanceOf(User::class)
        ->and($voided->void_reason)->not->toBeEmpty()
        ->and($voided->sold_at->equalTo($when))->toBeTrue();
});

test('user and sale relations resolve in both directions', function (): void {
    $user = User::factory()->create();
    $voider = User::factory()->create();
    $sale = Sale::factory()->voided()->create(['user_id' => $user->id, 'voided_by' => $voider->id]);

    expect($sale->recordedBy->is($user))->toBeTrue()
        ->and($sale->voidedBy->is($voider))->toBeTrue()
        ->and($user->sales->modelKeys())->toBe([$sale->id])
        ->and($voider->voidedSales->modelKeys())->toBe([$sale->id]);
});

test('item, refund and product relations resolve', function (): void {
    $sale = Sale::factory()->withItems(1)->create();
    $item = $sale->items->first();
    $refund = SaleRefund::factory()->create(['sale_id' => $sale->id]);
    $refundItem = SaleRefundItem::factory()->create(['sale_refund_id' => $refund->id, 'sale_item_id' => $item->id]);

    expect($item->sale->is($sale))->toBeTrue()
        ->and($item->product->saleItems->modelKeys())->toBe([$item->id])
        ->and($item->refundItems->modelKeys())->toBe([$refundItem->id])
        ->and($sale->refunds->modelKeys())->toBe([$refund->id])
        ->and($refund->sale->is($sale))->toBeTrue()
        ->and($refund->user)->toBeInstanceOf(User::class)
        ->and($refund->items->modelKeys())->toBe([$refundItem->id])
        ->and($refundItem->saleRefund->is($refund))->toBeTrue()
        ->and($refundItem->saleItem->is($item))->toBeTrue();
});

test('refundableQuantity is quantity minus refunded and never below zero', function (): void {
    expect(SaleItem::factory()->make(['quantity' => 5, 'refunded_quantity' => 0])->refundableQuantity())->toBe(5)
        ->and(SaleItem::factory()->make(['quantity' => 5, 'refunded_quantity' => 2])->refundableQuantity())->toBe(3)
        ->and(SaleItem::factory()->make(['quantity' => 5, 'refunded_quantity' => 5])->refundableQuantity())->toBe(0)
        ->and(SaleItem::factory()->make(['quantity' => 2, 'refunded_quantity' => 4])->refundableQuantity())->toBe(0);
});

test('a sale item defaults refunded_quantity to zero', function (): void {
    $item = SaleItem::factory()->create()->refresh();

    expect($item->refunded_quantity)->toBe(0);
});

test('the sale item factory snapshots product data unless overridden', function (): void {
    $product = Product::factory()->create(['purchase_price' => '3.33', 'selling_price' => '7.77']);
    $item = SaleItem::factory()->create(['product_id' => $product->id, 'quantity' => 3])->refresh();

    expect($item->product_name)->toBe($product->name)
        ->and($item->unit_price)->toBe('7.77')
        ->and($item->unit_cost)->toBe('3.33')
        ->and($item->line_total)->toBe('23.31')
        ->and($item->line_cost)->toBe('9.99');

    $custom = SaleItem::factory()->create([
        'product_id' => $product->id,
        'product_name' => 'Custom',
        'unit_price' => '1.00',
        'unit_cost' => '0.50',
        'line_total' => '2.00',
        'line_cost' => '1.00',
        'quantity' => 2,
    ]);

    expect($custom->product_name)->toBe('Custom')
        ->and($custom->line_total)->toBe('2.00');
});

test('a soft deleted product still resolves from the sale item', function (): void {
    $item = SaleItem::factory()->create();
    $item->product->delete();

    $fresh = SaleItem::query()->findOrFail($item->id);

    expect($fresh->product)->not->toBeNull()
        ->and($fresh->product->trashed())->toBeTrue();
});

test('the refund item factory derives refund, quantity and amounts from the sale item', function (): void {
    $item = SaleItem::factory()->create(['quantity' => 4]);
    $refundItem = SaleRefundItem::factory()->create(['sale_item_id' => $item->id, 'quantity' => 2])->refresh();

    expect($refundItem->saleRefund->sale_id)->toBe($item->sale_id)
        ->and($refundItem->quantity)->toBe(2)
        ->and($refundItem->amount)->toBe(number_format((float) $item->unit_price * 2, 2, '.', ''))
        ->and($refundItem->cost_amount)->toBe(number_format((float) $item->unit_cost * 2, 2, '.', ''))
        ->and($refundItem->returned_to_stock)->toBeTrue();

    $random = SaleRefundItem::factory()->create(['sale_item_id' => $item->id]);

    expect($random->quantity)->toBeBetween(1, 4);
});

test('the refund item factory keeps an explicitly given refund and amounts', function (): void {
    $item = SaleItem::factory()->create();
    $refund = SaleRefund::factory()->create(['sale_id' => $item->sale_id]);
    $refundItem = SaleRefundItem::factory()->create([
        'sale_item_id' => $item->id,
        'sale_refund_id' => $refund->id,
        'quantity' => 1,
        'amount' => '1.00',
        'cost_amount' => '0.40',
        'returned_to_stock' => false,
    ])->refresh();

    expect($refundItem->saleRefund->is($refund))->toBeTrue()
        ->and($refundItem->amount)->toBe('1.00')
        ->and($refundItem->cost_amount)->toBe('0.40')
        ->and($refundItem->returned_to_stock)->toBeFalse();
});

test('stock movements reference sales and refunds by morph alias', function (): void {
    $sale = Sale::factory()->create();
    $refund = SaleRefund::factory()->create(['sale_id' => $sale->id]);

    $saleMovement = StockMovement::factory()->initial()->create();
    $saleMovement->reference()->associate($sale)->save();
    $refundMovement = StockMovement::factory()->initial()->create();
    $refundMovement->reference()->associate($refund)->save();

    $this->assertDatabaseHas('stock_movements', ['id' => $saleMovement->id, 'reference_type' => 'sale', 'reference_id' => $sale->id]);
    $this->assertDatabaseHas('stock_movements', ['id' => $refundMovement->id, 'reference_type' => 'sale_refund', 'reference_id' => $refund->id]);

    expect($sale->stockMovements->modelKeys())->toBe([$saleMovement->id])
        ->and($refund->stockMovements->modelKeys())->toBe([$refundMovement->id])
        ->and($saleMovement->refresh()->reference->is($sale))->toBeTrue();
});

test('a user with sales cannot be deleted but deleting the voider nulls voided_by', function (): void {
    $sale = Sale::factory()->voided()->create();

    expect(fn () => $sale->recordedBy->delete())->toThrow(QueryException::class);

    $sale->voidedBy->delete();

    $this->assertDatabaseHas('sales', ['id' => $sale->id, 'voided_by' => null]);
});

test('restrict and cascade deletes behave as specified', function (): void {
    $item = SaleItem::factory()->create();
    $refundItem = SaleRefundItem::factory()->create(['sale_item_id' => $item->id]);

    expect(fn () => $item->product->forceDelete())->toThrow(QueryException::class)
        ->and(fn () => $item->delete())->toThrow(QueryException::class)
        ->and(fn () => $refundItem->saleRefund->sale->delete())->toThrow(QueryException::class)
        ->and(fn () => $refundItem->saleRefund->user->delete())->toThrow(QueryException::class);
});

test('deleting a sale without refunds cascades to its items', function (): void {
    $sale = Sale::factory()->withItems(2)->create();

    $sale->delete();

    $this->assertDatabaseMissing('sale_items', ['sale_id' => $sale->id]);
});

test('deleting a refund cascades to its refund items', function (): void {
    $refundItem = SaleRefundItem::factory()->create();

    $refundItem->saleRefund->delete();

    $this->assertDatabaseMissing('sale_refund_items', ['id' => $refundItem->id]);
});

test('a duplicate idempotency key is rejected', function (): void {
    $sale = Sale::factory()->create();

    expect(fn () => Sale::factory()->create(['idempotency_key' => $sale->idempotency_key]))
        ->toThrow(QueryException::class);
});
