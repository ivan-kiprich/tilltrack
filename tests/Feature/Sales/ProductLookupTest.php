<?php

declare(strict_types=1);

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Settings\ShopSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * @return list<string>
 */
function lookupPropKeys(mixed $value): array
{
    if (! is_array($value)) {
        return [];
    }

    $keys = [];

    foreach ($value as $key => $child) {
        $keys[] = (string) $key;
        array_push($keys, ...lookupPropKeys($child));
    }

    return $keys;
}

/**
 * @return array<string, mixed>
 */
function lookupProps(TestResponse $response): array
{
    /** @var array{props: array<string, mixed>} $page */
    $page = $response->viewData('page');

    return $page['props'];
}

function setLookupGlobalThreshold(int $threshold): void
{
    $settings = app(ShopSettings::class);
    $settings->low_stock_threshold = $threshold;
    $settings->save();
    app()->forgetInstance(ShopSettings::class);
}

/**
 * @param  array<string, mixed>  $query
 */
function lookup(array $query = []): TestResponse
{
    return test()->get(route('products.index', $query));
}

test('guests are redirected to the login page', function (): void {
    lookup()->assertRedirect(route('login'));
});

test('staff and owner can open the lookup page', function (string $role): void {
    $this->actingAs(User::factory()->{$role}()->create());

    lookup()->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->component('products/index')
        ->has('products.data')
        ->has('categories')
        ->where('filters', ['search' => null, 'category' => null]));
})->with(['staff', 'owner']);

test('users without a role are forbidden', function (): void {
    $this->actingAs(User::factory()->create());

    lookup()->assertForbidden();
});

test('inactive users are blocked', function (): void {
    $this->actingAs(User::factory()->staff()->inactive()->create());

    expect(lookup()->isOk())->toBeFalse();
});

test('items expose only the seller-safe fields and never cost data', function (string $role): void {
    Product::factory()->create(['selling_price' => '12.50', 'quantity' => 40]);
    $this->actingAs(User::factory()->{$role}()->create());

    $response = lookup()->assertOk();
    $item = lookupProps($response)['products']['data'][0];

    expect(array_keys($item))->toBe(['id', 'name', 'category', 'selling_price', 'quantity', 'stock_status'])
        ->and($item['selling_price'])->toBe('12.50')
        ->and($item['quantity'])->toBe(40);

    $keys = lookupPropKeys(lookupProps($response));

    foreach (['purchase_price', 'unit_cost', 'total_cost', 'profit'] as $forbidden) {
        expect($keys)->not->toContain($forbidden);
    }
})->with(['staff', 'owner']);

test('search is partial and case-insensitive', function (): void {
    Product::factory()->create(['name' => 'Green Tea Box']);
    Product::factory()->create(['name' => 'Coffee Beans']);
    $this->actingAs(User::factory()->staff()->create());

    lookup(['search' => '  TEA '])->assertInertia(fn (Assert $page): Assert => $page
        ->has('products.data', 1)
        ->where('products.data.0.name', 'Green Tea Box')
        ->where('filters.search', 'TEA'));
});

test('percent and underscore in the search are literal', function (): void {
    Product::factory()->create(['name' => '100% Juice']);
    Product::factory()->create(['name' => 'Plain Juice']);
    Product::factory()->create(['name' => 'A_B Cable']);
    Product::factory()->create(['name' => 'AxB Cable']);
    $this->actingAs(User::factory()->staff()->create());

    lookup(['search' => '%'])->assertInertia(fn (Assert $page): Assert => $page
        ->has('products.data', 1)->where('products.data.0.name', '100% Juice'));
    lookup(['search' => 'a_b'])->assertInertia(fn (Assert $page): Assert => $page
        ->has('products.data', 1)->where('products.data.0.name', 'A_B Cable'));
});

test('malformed or over-long search input does not fail', function (): void {
    Product::factory()->create();
    $this->actingAs(User::factory()->staff()->create());

    lookup(['search' => ['x']])->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page->where('filters.search', null)->has('products.data', 1));

    $response = lookup(['search' => str_repeat('a', 500)])->assertOk();

    expect(mb_strlen(lookupProps($response)['filters']['search']))->toBe(100);
});

test('the category filter includes descendant categories', function (): void {
    $root = Category::factory()->create();
    $child = Category::factory()->childOf($root)->create();
    $other = Category::factory()->create();
    Product::factory()->create(['category_id' => $root->id]);
    Product::factory()->create(['category_id' => $child->id]);
    Product::factory()->create(['category_id' => $other->id]);
    $this->actingAs(User::factory()->staff()->create());

    lookup(['category' => $root->id])->assertInertia(fn (Assert $page): Assert => $page
        ->has('products.data', 2)->where('filters.category', $root->id));
    lookup(['category' => $child->id])->assertInertia(fn (Assert $page): Assert => $page
        ->has('products.data', 1)->where('products.data.0.category', $child->name));
});

test('a malformed or unknown category is ignored', function (): void {
    $category = Category::factory()->create();
    Product::factory()->count(2)->create(['category_id' => $category->id]);
    $deleted = Category::factory()->create();
    $deleted->delete();
    $this->actingAs(User::factory()->staff()->create());

    foreach (['abc', '-1', '0', '99999', (string) $deleted->id] as $value) {
        lookup(['category' => $value])->assertOk()->assertInertia(fn (Assert $page): Assert => $page
            ->has('products.data', 2)->where('filters.category', null));
    }

    lookup(['category' => ['1']])->assertOk();
});

test('archived products are excluded and out-of-stock products are listed', function (): void {
    Product::factory()->create(['name' => 'Archived'])->delete();
    Product::factory()->outOfStock()->create(['name' => 'Gone']);
    $this->actingAs(User::factory()->staff()->create());

    lookup()->assertInertia(fn (Assert $page): Assert => $page
        ->has('products.data', 1)
        ->where('products.data.0.name', 'Gone')
        ->where('products.data.0.stock_status', 'out'));
});

test('stock status follows the effective threshold', function (?int $override, int $global, int $quantity, string $expected): void {
    setLookupGlobalThreshold($global);
    Product::factory()->create(['low_stock_threshold' => $override, 'quantity' => $quantity]);
    $this->actingAs(User::factory()->staff()->create());

    lookup()->assertInertia(fn (Assert $page): Assert => $page->where('products.data.0.stock_status', $expected));
})->with([
    'global applies' => [null, 5, 3, 'low'],
    'override wins, low' => [10, 1, 10, 'low'],
    'override wins, ok' => [2, 50, 3, 'ok'],
    'global zero' => [null, 0, 1, 'ok'],
]);

test('missing settings fall back to the product override only', function (): void {
    DB::table('settings')->where('group', 'shop')->delete();
    app()->forgetInstance(ShopSettings::class);
    Product::factory()->outOfStock()->create(['name' => 'A out']);
    Product::factory()->create(['name' => 'B override', 'low_stock_threshold' => 5, 'quantity' => 3]);
    Product::factory()->create(['name' => 'C plain', 'quantity' => 3]);
    $this->actingAs(User::factory()->staff()->create());

    lookup()->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->where('products.data.0.stock_status', 'out')
        ->where('products.data.1.stock_status', 'low')
        ->where('products.data.2.stock_status', 'ok'));
});

test('results are paginated and links keep the filters', function (): void {
    $category = Category::factory()->create();
    Product::factory()->count(26)->create(['category_id' => $category->id, 'name' => 'Widget '.fake()->unique()->numerify('####')]);
    $this->actingAs(User::factory()->staff()->create());

    $response = lookup(['search' => 'widget', 'category' => $category->id])->assertOk();
    $products = lookupProps($response)['products'];

    expect($products['data'])->toHaveCount(25)
        ->and($products['meta']['total'])->toBe(26)
        ->and($products['links']['next'])->toContain('search=widget')->toContain('category='.$category->id);
});

test('categories are a path-labelled list and rows avoid N+1 queries', function (): void {
    $root = Category::factory()->create(['name' => 'Drinks']);
    $child = Category::factory()->childOf($root)->create(['name' => 'Tea']);
    Product::factory()->count(5)->create(['category_id' => $child->id]);
    $this->actingAs(User::factory()->staff()->create());

    DB::enableQueryLog();
    $response = lookup()->assertOk();
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect(lookupProps($response)['categories'])->toContain(['id' => $child->id, 'name' => 'Drinks > Tea'])
        ->and($queries)->toBeLessThan(20);
});

test('stock status agrees with the product model and the admin scopes', function (?int $override, int $global, int $quantity): void {
    setLookupGlobalThreshold($global);
    $product = Product::factory()->create(['low_stock_threshold' => $override, 'quantity' => $quantity]);
    $this->actingAs(User::factory()->staff()->create());

    $expected = match (true) {
        $product->isOutOfStock() => 'out',
        $product->isLowStock() => 'low',
        default => 'ok',
    };

    expect(Product::query()->outOfStock()->whereKey($product->id)->exists())->toBe($expected === 'out')
        ->and(Product::query()->lowStock()->whereKey($product->id)->exists())->toBe($expected === 'low');

    lookup()->assertInertia(fn (Assert $page): Assert => $page->where('products.data.0.stock_status', $expected));
})->with(
    collect([null, 0, 2, 5])->crossJoin([0, 3, 5], [0, 1, 2, 3, 5, 6])
        ->mapWithKeys(fn (array $row): array => ['override='.($row[0] ?? 'null').' global='.$row[1].' qty='.$row[2] => $row])
        ->all(),
);
