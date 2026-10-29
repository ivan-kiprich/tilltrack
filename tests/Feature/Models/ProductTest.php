<?php

declare(strict_types=1);

use App\Models\Category;
use App\Models\Product;
use App\Settings\ShopSettings;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Schema;

/**
 * @param  array<string, mixed>  $attributes
 */
function setGlobalThreshold(int $value): void
{
    $settings = app(ShopSettings::class);
    $settings->low_stock_threshold = $value;
    $settings->save();
}

function makeProduct(int $quantity, ?int $threshold = null, array $attributes = []): Product
{
    return Product::factory()->create([
        'quantity' => $quantity,
        'low_stock_threshold' => $threshold,
        ...$attributes,
    ]);
}

test('the products table has the expected columns', function (): void {
    expect(Schema::getColumnListing('products'))->toEqualCanonicalizing([
        'id', 'category_id', 'name', 'sku', 'purchase_price', 'selling_price',
        'quantity', 'low_stock_threshold', 'created_at', 'updated_at', 'deleted_at',
    ]);

    $columns = collect(Schema::getColumns('products'))->keyBy('name');

    foreach (['sku', 'low_stock_threshold', 'deleted_at'] as $nullable) {
        expect($columns[$nullable]['nullable'])->toBeTrue();
    }

    foreach (['category_id', 'name', 'purchase_price', 'selling_price', 'quantity'] as $required) {
        expect($columns[$required]['nullable'])->toBeFalse();
    }

    expect(mb_trim((string) $columns['quantity']['default'], "'\""))->toBe('0');
});

test('the products table has the expected indexes', function (): void {
    $indexes = collect(Schema::getIndexes('products'));

    expect($indexes->contains(fn (array $i): bool => $i['columns'] === ['sku'] && $i['unique']))->toBeTrue();

    foreach (['name', 'quantity', 'category_id'] as $column) {
        expect($indexes->contains(fn (array $i): bool => $i['columns'] === [$column] && ! $i['unique']))
            ->toBeTrue("Missing non-unique index on {$column}");
    }
});

test('category_id is a foreign key that restricts deletes', function (): void {
    $foreignKeys = Schema::getForeignKeys('products');

    expect($foreignKeys)->toHaveCount(1)
        ->and($foreignKeys[0]['columns'])->toBe(['category_id'])
        ->and($foreignKeys[0]['foreign_table'])->toBe('categories')
        ->and($foreignKeys[0]['foreign_columns'])->toBe(['id'])
        ->and(mb_strtolower($foreignKeys[0]['on_delete']))->toBe('restrict');
});

test('deleting a category with an active product is refused', function (): void {
    $product = Product::factory()->create();

    expect(fn () => $product->category->delete())->toThrow(QueryException::class);

    expect(Category::query()->whereKey($product->category_id)->exists())->toBeTrue()
        ->and(Product::query()->whereKey($product->id)->exists())->toBeTrue();
});

test('deleting a category with only an archived product is refused', function (): void {
    $product = Product::factory()->create();
    $product->delete();

    expect(fn () => $product->category->delete())->toThrow(QueryException::class);

    expect(Category::query()->whereKey($product->category_id)->exists())->toBeTrue()
        ->and(Product::withTrashed()->whereKey($product->id)->exists())->toBeTrue();
});

test('an empty category can still be deleted', function (): void {
    $category = Category::factory()->create();

    expect($category->delete())->toBeTrue()
        ->and(Category::query()->whereKey($category->id)->exists())->toBeFalse();
});

test('a duplicate sku is rejected', function (): void {
    Product::factory()->create(['sku' => 'ABC-1']);

    Product::factory()->create(['sku' => 'ABC-1']);
})->throws(UniqueConstraintViolationException::class);

test('a sku of an archived product cannot be reused', function (): void {
    Product::factory()->create(['sku' => 'ABC-1'])->delete();

    Product::factory()->create(['sku' => 'ABC-1']);
})->throws(UniqueConstraintViolationException::class);

test('several products may have a null sku', function (): void {
    Product::factory()->count(2)->create(['sku' => null]);

    expect(Product::query()->whereNull('sku')->count())->toBe(2);
});

test('blank and whitespace skus are stored as null', function (): void {
    $blank = Product::factory()->create(['sku' => '']);
    $spaces = Product::factory()->create(['sku' => '   ']);

    expect($blank->fresh()->sku)->toBeNull()
        ->and($spaces->fresh()->sku)->toBeNull();
});

test('a sku is trimmed and keeps its case', function (): void {
    $product = Product::factory()->create(['sku' => '  ab-12  ']);

    expect($product->fresh()->sku)->toBe('ab-12');
});

test('products with the same name may share a category and the name is trimmed', function (): void {
    $category = Category::factory()->create();

    $first = Product::factory()->create(['category_id' => $category->id, 'name' => '  Cable  ']);
    $second = Product::factory()->create(['category_id' => $category->id, 'name' => 'Cable']);

    expect($first->fresh()->name)->toBe('Cable')
        ->and($second->fresh()->name)->toBe('Cable');
});

test('a product can belong to a level three category', function (): void {
    $root = Category::factory()->create();
    $child = Category::factory()->childOf($root)->create();
    $grandchild = Category::factory()->childOf($child)->create();

    $product = Product::factory()->create(['category_id' => $grandchild->id]);

    expect($product->category->is($grandchild))->toBeTrue();
});

test('the category and products relations resolve and archived products are excluded', function (): void {
    $category = Category::factory()->create();
    $active = Product::factory()->create(['category_id' => $category->id]);
    $archived = Product::factory()->create(['category_id' => $category->id]);
    $archived->delete();

    expect($active->category->is($category))->toBeTrue()
        ->and($category->products->pluck('id')->all())->toBe([$active->id])
        ->and($category->products()->withTrashed()->count())->toBe(2);
});

test('prices are two decimal strings and stock fields are integers', function (): void {
    $product = Product::factory()->create([
        'purchase_price' => 12.5,
        'selling_price' => '20',
        'quantity' => 4,
        'low_stock_threshold' => 2,
    ])->fresh();

    expect($product->purchase_price)->toBe('12.50')
        ->and($product->selling_price)->toBe('20.00')
        ->and($product->quantity)->toBe(4)
        ->and($product->low_stock_threshold)->toBe(2)
        ->and($product->category_id)->toBeInt();
});

test('quantity is not mass assignable and defaults to zero', function (): void {
    $category = Category::factory()->create();

    $product = Product::create([
        'category_id' => $category->id,
        'name' => 'Widget',
        'purchase_price' => '1.00',
        'selling_price' => '2.00',
        'quantity' => 50,
    ]);

    expect($product->quantity)->toBe(0)
        ->and($product->fresh()->quantity)->toBe(0)
        ->and(new Product()->quantity)->toBe(0);
});

test('a product can be archived and restored', function (): void {
    $product = Product::factory()->create();

    $product->delete();

    expect($product->deleted_at)->not->toBeNull()
        ->and(Product::query()->whereKey($product->id)->exists())->toBeFalse();

    $product->restore();

    expect(Product::query()->whereKey($product->id)->exists())->toBeTrue()
        ->and($product->fresh()->deleted_at)->toBeNull();
});

test('the effective threshold falls back to the global value only when there is no override', function (): void {
    expect(Product::globalLowStockThreshold())->toBe(5)
        ->and(Product::factory()->make()->effectiveLowStockThreshold())->toBe(5)
        ->and(Product::factory()->withThreshold(2)->make()->effectiveLowStockThreshold())->toBe(2)
        ->and(Product::factory()->withThreshold(0)->make()->effectiveLowStockThreshold())->toBe(0);

    setGlobalThreshold(12);

    expect(Product::factory()->withThreshold(2)->make()->effectiveLowStockThreshold())->toBe(2);
});

test('changing the global threshold takes effect without re-instantiation', function (): void {
    $product = makeProduct(8);
    $overridden = makeProduct(8, 2);

    expect($product->effectiveLowStockThreshold())->toBe(5)
        ->and($product->isLowStock())->toBeFalse()
        ->and(Product::lowStock()->pluck('id')->all())->toBe([]);

    setGlobalThreshold(10);

    expect($product->effectiveLowStockThreshold())->toBe(10)
        ->and($product->isLowStock())->toBeTrue()
        ->and($overridden->isLowStock())->toBeFalse()
        ->and(Product::lowStock()->pluck('id')->all())->toBe([$product->id]);
});

test('the scopes split a stock ladder under the default threshold', function (): void {
    $out = makeProduct(0);
    $one = makeProduct(1);
    $five = makeProduct(5);
    $six = makeProduct(6);

    expect(Product::lowStock()->pluck('id')->sort()->values()->all())->toBe([$one->id, $five->id])
        ->and(Product::outOfStock()->pluck('id')->all())->toBe([$out->id])
        ->and(Product::lowStock()->whereKey($six->id)->exists())->toBeFalse();
});

test('an own threshold overrides the global one in both directions', function (): void {
    $stricter = makeProduct(3, 2);
    $looser = makeProduct(8, 10);

    expect(Product::lowStock()->pluck('id')->all())->toBe([$looser->id])
        ->and(Product::lowStock()->whereKey($stricter->id)->exists())->toBeFalse()
        ->and(Product::outOfStock()->count())->toBe(0);
});

test('a threshold of zero means out of stock only', function (): void {
    $out = makeProduct(0, 0);
    $one = makeProduct(1, 0);

    expect(Product::lowStock()->count())->toBe(0)
        ->and(Product::outOfStock()->pluck('id')->all())->toBe([$out->id])
        ->and($one->isLowStock())->toBeFalse();

    Product::query()->delete();
    setGlobalThreshold(0);

    $globalOut = makeProduct(0);
    $globalOne = makeProduct(1);

    expect(Product::lowStock()->count())->toBe(0)
        ->and(Product::outOfStock()->pluck('id')->all())->toBe([$globalOut->id])
        ->and($globalOut->isLowStock())->toBeFalse()
        ->and($globalOne->isLowStock())->toBeFalse();
});

test('the instance helpers agree with the scopes for every fixture', function (int $quantity, ?int $threshold, int $global): void {
    setGlobalThreshold($global);
    $product = makeProduct($quantity, $threshold);

    expect($product->isLowStock())->toBe(Product::lowStock()->whereKey($product->id)->exists())
        ->and($product->isOutOfStock())->toBe(Product::outOfStock()->whereKey($product->id)->exists())
        ->and($product->isLowStock() && $product->isOutOfStock())->toBeFalse();
})->with([
    'out, default' => [0, null, 5],
    'one, default' => [1, null, 5],
    'at global' => [5, null, 5],
    'above global' => [6, null, 5],
    'out, override 0' => [0, 0, 5],
    'one, override 0' => [1, 0, 5],
    'below override' => [3, 2, 5],
    'above override' => [3, 2, 1],
    'at override' => [10, 10, 5],
    'global zero, one' => [1, null, 0],
    'global zero, out' => [0, null, 0],
    'global ten' => [8, null, 10],
]);

test('archived products are excluded from both scopes', function (): void {
    makeProduct(0)->delete();
    makeProduct(2)->delete();

    expect(Product::lowStock()->count())->toBe(0)
        ->and(Product::outOfStock()->count())->toBe(0);
});

test('lowStock combines with category filters and keeps its grouping', function (): void {
    $root = Category::factory()->create();
    $child = Category::factory()->childOf($root)->create();
    $other = Category::factory()->create();

    $inTree = makeProduct(2, null, ['category_id' => $child->id]);
    makeProduct(2, null, ['category_id' => $other->id]);
    makeProduct(50, null, ['category_id' => $child->id]);
    $outsideHealthy = makeProduct(50, null, ['category_id' => $other->id]);

    $ids = Product::lowStock()->whereIn('category_id', $root->selfAndDescendantIds())->pluck('id')->all();

    expect($ids)->toBe([$inTree->id]);

    $withOr = Product::query()->where('id', $outsideHealthy->id)->orWhere(fn ($q) => $q->lowStock()->where('category_id', $child->id));

    expect($withOr->pluck('id')->sort()->values()->all())->toBe([$inTree->id, $outsideHealthy->id]);
});

test('the scopes are safe to use with joins', function (): void {
    $product = makeProduct(2);

    $ids = Product::lowStock()->join('categories', 'categories.id', '=', 'products.category_id')->pluck('products.id')->all();

    expect($ids)->toBe([$product->id]);
});

test('the factory defaults describe a healthy priced product', function (): void {
    $product = Product::factory()->create();

    expect($product->category)->toBeInstanceOf(Category::class)
        ->and($product->sku)->toBeNull()
        ->and($product->low_stock_threshold)->toBeNull()
        ->and($product->isLowStock())->toBeFalse()
        ->and($product->isOutOfStock())->toBeFalse()
        ->and($product->purchase_price)->toMatch('/^\d+\.\d{2}$/')
        ->and($product->selling_price)->toMatch('/^\d+\.\d{2}$/')
        ->and((float) $product->selling_price)->toBeGreaterThanOrEqual((float) $product->purchase_price);
});

test('the factory states set stock, threshold and sku', function (): void {
    $low = Product::factory()->lowStock()->create();
    $out = Product::factory()->outOfStock()->create();
    $threshold = Product::factory()->withThreshold(3)->create();
    $both = Product::factory()->withThreshold(3)->lowStock()->create();
    $reversed = Product::factory()->lowStock()->withThreshold(3)->create();

    expect($low->isLowStock())->toBeTrue()
        ->and($out->quantity)->toBe(0)
        ->and($out->isOutOfStock())->toBeTrue()
        ->and($threshold->low_stock_threshold)->toBe(3)
        ->and($both->isLowStock())->toBeTrue()
        ->and($reversed->isLowStock())->toBeTrue();
});

test('the withSku state produces distinct skus within the column length', function (): void {
    $products = Product::factory()->withSku()->count(20)->create();

    $skus = $products->pluck('sku');

    expect($skus->filter()->unique())->toHaveCount(20)
        ->and($skus->every(fn (string $sku): bool => mb_strlen($sku) <= 64))->toBeTrue();
});
