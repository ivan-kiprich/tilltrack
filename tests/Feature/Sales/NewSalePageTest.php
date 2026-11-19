<?php

declare(strict_types=1);

use App\Models\Category;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Settings\ShopSettings;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * @return list<string>
 */
function saleScreenKeys(mixed $value): array
{
    if (! is_array($value)) {
        return [];
    }

    $keys = [];

    foreach ($value as $key => $child) {
        $keys[] = (string) $key;
        array_push($keys, ...saleScreenKeys($child));
    }

    return $keys;
}

/**
 * @param  array<string, mixed>  $query
 */
function saleSearch(array $query = []): TestResponse
{
    return test()->getJson(route('sales.products', $query));
}

/**
 * @return list<string>
 */
function saleSearchNames(TestResponse $response): array
{
    return array_column($response->json('data'), 'name');
}

test('owner and staff see the new sale page with a key and the category tree', function (string $role): void {
    $root = Category::factory()->create(['name' => 'Drinks']);
    $child = Category::factory()->childOf($root)->create(['name' => 'Soda']);
    $this->actingAs(User::factory()->{$role}()->create());

    $this->get(route('sales.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('sales/create')
            ->whereType('idempotencyKey', 'string')
            ->where('categories', [
                ['id' => $root->id, 'name' => 'Drinks', 'parent_id' => null],
                ['id' => $child->id, 'name' => 'Soda', 'parent_id' => $root->id],
            ]));
})->with(['owner', 'staff']);

test('each page load gets a fresh uuid idempotency key', function (): void {
    $this->actingAs(User::factory()->staff()->create());

    $keys = [];

    foreach ([1, 2] as $_) {
        $response = $this->get(route('sales.create'))->assertOk();
        $keys[] = $response->viewData('page')['props']['idempotencyKey'];
    }

    expect($keys[0])->toMatch('/^[0-9a-f-]{36}$/')->not->toBe($keys[1]);
});

test('guests are redirected from the page and get 401 from the search', function (): void {
    $this->get(route('sales.create'))->assertRedirect(route('login'));
    saleSearch()->assertUnauthorized();
});

test('inactive users are blocked on both endpoints', function (): void {
    $this->actingAs(User::factory()->staff()->inactive()->create());

    expect($this->get(route('sales.create'))->isOk())->toBeFalse();
    saleSearch()->assertUnauthorized();
});

test('users without a role are forbidden on both endpoints', function (): void {
    $this->actingAs(User::factory()->create());

    $this->get(route('sales.create'))->assertForbidden();
    saleSearch()->assertForbidden();
});

test('search returns only in-stock, non-archived matches, case-insensitively', function (): void {
    Product::factory()->create(['name' => 'Cola Zero', 'quantity' => 5]);
    Product::factory()->create(['name' => 'Diet COLA', 'quantity' => 5]);
    Product::factory()->create(['name' => 'Cola Empty', 'quantity' => 0]);
    Product::factory()->create(['name' => 'Cola Archived', 'quantity' => 5])->delete();
    Product::factory()->create(['name' => 'Water', 'quantity' => 5]);
    $this->actingAs(User::factory()->staff()->create());

    expect(saleSearchNames(saleSearch(['search' => 'cola'])))->toBe(['Cola Zero', 'Diet COLA']);
});

test('percent and underscore in the search are literal', function (): void {
    Product::factory()->create(['name' => '100% Juice']);
    Product::factory()->create(['name' => 'A_B Pack']);
    Product::factory()->create(['name' => 'Other']);
    $this->actingAs(User::factory()->staff()->create());

    expect(saleSearchNames(saleSearch(['search' => '%'])))->toBe(['100% Juice'])
        ->and(saleSearchNames(saleSearch(['search' => '_'])))->toBe(['A_B Pack']);
});

test('malformed search and category inputs are ignored', function (): void {
    Product::factory()->count(2)->create();
    $gone = Category::factory()->create();
    $gone->delete();
    $this->actingAs(User::factory()->staff()->create());

    foreach ([['search' => ['x']], ['category' => 'abc'], ['category' => (string) $gone->id]] as $query) {
        saleSearch($query)->assertOk()->assertJsonCount(2, 'data');
    }
});

test('a parent category includes products of its descendants', function (): void {
    $root = Category::factory()->create();
    $child = Category::factory()->childOf($root)->create();
    $other = Category::factory()->create();
    Product::factory()->create(['category_id' => $root->id, 'name' => 'Root item']);
    Product::factory()->create(['category_id' => $child->id, 'name' => 'Child item']);
    Product::factory()->create(['category_id' => $other->id, 'name' => 'Other item']);
    $this->actingAs(User::factory()->staff()->create());

    expect(saleSearchNames(saleSearch(['category' => (string) $root->id])))->toBe(['Child item', 'Root item']);
});

test('results are capped at 25 and ordered by name then id', function (): void {
    foreach (range(1, 30) as $number) {
        Product::factory()->create(['name' => sprintf('Item %02d', $number)]);
    }
    $this->actingAs(User::factory()->staff()->create());

    $names = saleSearchNames(saleSearch());

    expect($names)->toHaveCount(25)
        ->and($names[0])->toBe('Item 01')
        ->and($names[24])->toBe('Item 25');
});

test('items expose exactly the seller-safe keys and no cost data anywhere', function (string $role): void {
    Product::factory()->create(['selling_price' => '12.50', 'quantity' => 40]);
    $this->actingAs(User::factory()->{$role}()->create());

    $json = saleSearch()->assertOk();
    $page = $this->get(route('sales.create'))->assertOk()->viewData('page')['props'];

    expect(array_keys($json->json('data.0')))->toBe(['id', 'name', 'category', 'selling_price', 'quantity', 'stock_status'])
        ->and($json->json('data.0.selling_price'))->toBe('12.50');

    foreach ([saleScreenKeys($json->json()), saleScreenKeys($page)] as $keys) {
        expect($keys)
            ->not->toContain('purchase_price')
            ->not->toContain('unit_cost')
            ->not->toContain('total_cost')
            ->not->toContain('profit');
    }
})->with(['owner', 'staff']);

test('stock status is low at the threshold and never out', function (): void {
    $settings = app(ShopSettings::class);
    $settings->low_stock_threshold = 5;
    $settings->save();
    app()->forgetInstance(ShopSettings::class);
    Product::factory()->create(['name' => 'A low', 'quantity' => 5]);
    Product::factory()->create(['name' => 'B fine', 'quantity' => 6]);
    $this->actingAs(User::factory()->staff()->create());

    expect(array_column(saleSearch()->json('data'), 'stock_status', 'name'))
        ->toBe(['A low' => 'low', 'B fine' => 'ok']);
});

test('missing shop settings still return 200 and no sale is created', function (): void {
    DB::table('settings')->where('group', 'shop')->delete();
    app()->forgetInstance(ShopSettings::class);
    Product::factory()->create(['quantity' => 3]);
    $this->actingAs(User::factory()->staff()->create());

    saleSearch()->assertOk()->assertJsonPath('data.0.stock_status', 'ok');
    $this->get(route('sales.create'))->assertOk();

    expect(Sale::query()->count())->toBe(0);
});

test('an unreadable settings table logs a warning and falls back to null', function (): void {
    Log::spy();
    app()->bind(ShopSettings::class, function (): never {
        throw new QueryException('sqlite', 'select 1', [], new RuntimeException('no such table'));
    });

    expect(Product::globalLowStockThresholdOrNull())->toBeNull();

    Log::shouldHaveReceived('warning')->once();
});

test('missing settings return null without logging', function (): void {
    Log::spy();
    DB::table('settings')->where('group', 'shop')->delete();
    app()->forgetInstance(ShopSettings::class);

    expect(Product::globalLowStockThresholdOrNull())->toBeNull();

    Log::shouldNotHaveReceived('warning');
});

test('the configured threshold is returned when settings exist', function (): void {
    $settings = app(ShopSettings::class);
    $settings->low_stock_threshold = 7;
    $settings->save();
    app()->forgetInstance(ShopSettings::class);

    expect(Product::globalLowStockThresholdOrNull())->toBe(7);
});

test('an exclamation mark in the search is literal', function (): void {
    Product::factory()->create(['name' => 'Wow! Chips']);
    Product::factory()->create(['name' => 'Wow Chips']);
    $this->actingAs(User::factory()->staff()->create());

    expect(saleSearchNames(saleSearch(['search' => '!'])))->toBe(['Wow! Chips']);
});

test('a blank or overlong search is sanitized', function (): void {
    Product::factory()->create(['name' => 'Alpha']);
    $this->actingAs(User::factory()->staff()->create());

    saleSearch(['search' => '   '])->assertOk()->assertJsonCount(1, 'data');
    saleSearch(['search' => str_repeat('a', 300)])->assertOk()->assertJsonCount(0, 'data');
    saleSearch(['category' => '0'])->assertOk()->assertJsonCount(1, 'data');
});

test('the category picker lists every category by name with its parent', function (): void {
    $root = Category::factory()->create(['name' => 'Zeta']);
    $child = Category::factory()->create(['name' => 'Alpha', 'parent_id' => $root->id]);

    expect(Category::treeForPicker())->toBe([
        ['id' => $child->id, 'name' => 'Alpha', 'parent_id' => $root->id],
        ['id' => $root->id, 'name' => 'Zeta', 'parent_id' => null],
    ]);
});

test('product scopes match names literally and filter by category tree', function (): void {
    $root = Category::factory()->create();
    $child = Category::factory()->create(['parent_id' => $root->id]);
    $inChild = Product::factory()->create(['name' => 'Tea 50%', 'category_id' => $child->id]);
    Product::factory()->create(['name' => 'Tea 50x']);

    expect(Product::query()->matchingName('50%')->pluck('id')->all())->toBe([$inChild->id])
        ->and(Product::query()->inCategoryTree($root)->pluck('id')->all())->toBe([$inChild->id]);
});
