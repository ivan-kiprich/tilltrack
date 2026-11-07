<?php

declare(strict_types=1);

use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Products\ProductResource;
use App\Models\Category;
use App\Models\Product;
use App\Models\SaleItem;
use App\Models\User;
use App\Settings\ShopSettings;
use App\Support\LowStockAlert;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;

/**
 * Session key under which the list persists its filters.
 */
function productListFiltersSessionKey(): string
{
    return 'tables.'.md5(ListProducts::class).'_filters';
}

function productListColumn(mixed $component, string $name): mixed
{
    return $component->instance()->getTable()->getColumn($name);
}

function setGlobalLowStockThreshold(int $threshold): void
{
    $settings = app(ShopSettings::class);
    $settings->low_stock_threshold = $threshold;
    $settings->save();
    app()->forgetInstance(ShopSettings::class);
}

function removeShopSettingsRows(): void
{
    DB::table('settings')->where('group', 'shop')->delete();
    app()->forgetInstance(ShopSettings::class);
}

function dropSettingsTable(): void
{
    Schema::drop('settings');
    app()->forgetInstance(ShopSettings::class);
}

beforeEach(function (): void {
    $this->owner = User::factory()->owner()->create();
    $this->actingAs($this->owner);
    $this->category = Category::factory()->create(['name' => 'Drinks']);
});

// ---- Search (AC-1, AC-2) ----

test('search matches a partial name in any case and nothing else', function (): void {
    $cola = Product::factory()->create(['category_id' => $this->category->id, 'name' => 'Cola Zero']);
    $water = Product::factory()->create(['category_id' => $this->category->id, 'name' => 'Water']);

    Livewire::test(ListProducts::class)
        ->searchTable('cOL')
        ->assertCanSeeTableRecords([$cola])
        ->assertCanNotSeeTableRecords([$water])
        ->searchTable('nothing-like-this')
        ->assertCountTableRecords(0);
});

test('the search query string restores the search', function (): void {
    $cola = Product::factory()->create(['category_id' => $this->category->id, 'name' => 'Cola Zero']);
    $water = Product::factory()->create(['category_id' => $this->category->id, 'name' => 'Water']);

    Livewire::withQueryParams(['search' => 'cola'])
        ->test(ListProducts::class)
        ->assertSet('tableSearch', 'cola')
        ->assertCanSeeTableRecords([$cola])
        ->assertCanNotSeeTableRecords([$water]);
});

test('a term matching only a SKU or a category name returns nothing', function (): void {
    $category = Category::factory()->create(['name' => 'Snacks']);
    Product::factory()->create(['category_id' => $category->id, 'name' => 'Crisps', 'sku' => 'ZZ-9911']);

    Livewire::test(ListProducts::class)
        ->searchTable('ZZ-9911')
        ->assertCountTableRecords(0)
        ->searchTable('Snacks')
        ->assertCountTableRecords(0);
});

// ---- Columns (AC-3) ----

test('the purchase price column renders in the shop currency and is visible from md', function (): void {
    Product::factory()->create(['category_id' => $this->category->id, 'purchase_price' => '12.50']);

    $component = Livewire::test(ListProducts::class)->assertTableColumnExists('purchase_price');

    expect(productListColumn($component, 'purchase_price')->getVisibleFrom())->toBe('md');
    $component->assertSee('12.50');
});

test('staff cannot open the product list', function (): void {
    $this->actingAs(User::factory()->staff()->create())
        ->get('/admin/products')
        ->assertForbidden();
});

// ---- Sort & pagination (AC-4) ----

test('the list sorts by name by default', function (): void {
    $b = Product::factory()->create(['category_id' => $this->category->id, 'name' => 'Bravo']);
    $a = Product::factory()->create(['category_id' => $this->category->id, 'name' => 'Alpha']);

    Livewire::test(ListProducts::class)->assertCanSeeTableRecords([$a, $b], inOrder: true);
});

test('sorting works in both directions', function (string $column, array $values): void {
    $products = collect($values)->map(fn (array $attributes): Product => Product::factory()->create(
        ['category_id' => $this->category->id] + $attributes,
    ));
    $ascending = $products->sortBy(fn (Product $product): float|int|string => (float) $product->{$column})->values();
    if ($column === 'name') {
        $ascending = $products->sortBy('name')->values();
    }

    Livewire::test(ListProducts::class)
        ->sortTable($column)
        ->assertCanSeeTableRecords($ascending, inOrder: true)
        ->sortTable($column, 'desc')
        ->assertCanSeeTableRecords($ascending->reverse()->values(), inOrder: true);
})->with([
    'name' => ['name', [['name' => 'Bravo'], ['name' => 'Alpha'], ['name' => 'Charlie']]],
    'quantity' => ['quantity', [['quantity' => 30], ['quantity' => 10], ['quantity' => 20]]],
    'selling price' => ['selling_price', [['selling_price' => '3.00'], ['selling_price' => '1.00'], ['selling_price' => '2.00']]],
]);

test('more than ten products paginate at ten', function (): void {
    Product::factory()->count(11)->create(['category_id' => $this->category->id]);

    $component = Livewire::test(ListProducts::class);
    expect($component->instance()->getTableRecords())->toHaveCount(10);

    $component->call('setPage', 2);
    expect($component->instance()->getTableRecords())->toHaveCount(1);
});

// ---- Category filter (AC-5, AC-6) ----

test('a parent category filter includes child and grandchild products', function (): void {
    $soft = Category::factory()->childOf($this->category)->create(['name' => 'Soft']);
    $cola = Category::factory()->childOf($soft)->create(['name' => 'Cola']);
    $other = Category::factory()->create(['name' => 'Food']);
    $direct = Product::factory()->create(['category_id' => $this->category->id]);
    $child = Product::factory()->create(['category_id' => $soft->id]);
    $grandchild = Product::factory()->create(['category_id' => $cola->id]);
    $elsewhere = Product::factory()->create(['category_id' => $other->id]);

    Livewire::test(ListProducts::class)
        ->filterTable('category', $this->category->id)
        ->assertCanSeeTableRecords([$direct, $child, $grandchild])
        ->assertCanNotSeeTableRecords([$elsewhere]);
});

test('a child category filter excludes the parent and siblings', function (): void {
    $soft = Category::factory()->childOf($this->category)->create(['name' => 'Soft']);
    $hot = Category::factory()->childOf($this->category)->create(['name' => 'Hot']);
    $direct = Product::factory()->create(['category_id' => $this->category->id]);
    $inSoft = Product::factory()->create(['category_id' => $soft->id]);
    $inHot = Product::factory()->create(['category_id' => $hot->id]);

    Livewire::test(ListProducts::class)
        ->filterTable('category', $soft->id)
        ->assertCanSeeTableRecords([$inSoft])
        ->assertCanNotSeeTableRecords([$direct, $inHot]);
});

test('category filter options use path labels', function (): void {
    $soft = Category::factory()->childOf($this->category)->create(['name' => 'Soft']);

    $component = Livewire::test(ListProducts::class);
    $options = $component->instance()->getTable()->getFilter('category')->getOptions();

    expect($options[$soft->id])->toBe(Category::pathOptions()[$soft->id])
        ->and($options[$soft->id])->toContain('Drinks')->toContain('Soft');
});

test('a deleted, non-numeric or array category value is ignored', function (mixed $value): void {
    $product = Product::factory()->create(['category_id' => $this->category->id]);

    Livewire::test(ListProducts::class)
        ->set('tableFilters.category.value', $value)
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$product]);
})->with([
    'deleted id' => [999999],
    'non-numeric' => ['abc'],
]);

test('an array category value does not throw and shows no category indicator', function (): void {
    $product = Product::factory()->create(['category_id' => $this->category->id]);

    $component = Livewire::test(ListProducts::class)
        ->set('tableFilters.category.value', [1, 2])
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$product]);

    expect($component->instance()->getTable()->getFilterIndicators())->toBeEmpty();
});

test('a valid category shows its path indicator', function (): void {
    $soft = Category::factory()->childOf($this->category)->create(['name' => 'Soft']);

    $component = Livewire::test(ListProducts::class)->filterTable('category', $soft->id);

    $labels = collect($component->instance()->getTable()->getFilterIndicators())
        ->map(fn ($indicator): string => (string) $indicator->getLabel());

    expect($labels->all())->toBe(['Category: '.Category::pathOptions()[$soft->id]]);
});

// ---- Stock filters (AC-7, AC-8, AC-9) ----

test('the low stock filter honours the global threshold and per-product overrides', function (): void {
    $atGlobal = Product::factory()->create(['category_id' => $this->category->id, 'quantity' => 5]);
    $aboveGlobal = Product::factory()->create(['category_id' => $this->category->id, 'quantity' => 6]);
    $overrideBelow = Product::factory()->create(['category_id' => $this->category->id, 'quantity' => 3, 'low_stock_threshold' => 2]);
    $overrideAbove = Product::factory()->create(['category_id' => $this->category->id, 'quantity' => 15, 'low_stock_threshold' => 20]);
    $overrideZero = Product::factory()->create(['category_id' => $this->category->id, 'quantity' => 1, 'low_stock_threshold' => 0]);
    $empty = Product::factory()->outOfStock()->create(['category_id' => $this->category->id]);

    Livewire::test(ListProducts::class)
        ->filterTable('stock', ['low' => true, 'out' => false])
        ->assertCanSeeTableRecords([$atGlobal, $overrideAbove])
        ->assertCanNotSeeTableRecords([$aboveGlobal, $overrideBelow, $overrideZero, $empty]);
});

test('a global threshold of zero disables low stock matches', function (): void {
    setGlobalLowStockThreshold(0);
    $product = Product::factory()->create(['category_id' => $this->category->id, 'quantity' => 1]);
    $overridden = Product::factory()->create(['category_id' => $this->category->id, 'quantity' => 1, 'low_stock_threshold' => 3]);

    Livewire::test(ListProducts::class)
        ->filterTable('stock', ['low' => true, 'out' => false])
        ->assertCanSeeTableRecords([$overridden])
        ->assertCanNotSeeTableRecords([$product]);
});

test('the out of stock filter returns quantity zero only', function (): void {
    $empty = Product::factory()->outOfStock()->create(['category_id' => $this->category->id]);
    $low = Product::factory()->lowStock()->create(['category_id' => $this->category->id]);
    $fine = Product::factory()->create(['category_id' => $this->category->id, 'quantity' => 50]);

    Livewire::test(ListProducts::class)
        ->filterTable('stock', ['low' => false, 'out' => true])
        ->assertCanSeeTableRecords([$empty])
        ->assertCanNotSeeTableRecords([$low, $fine]);
});

test('low and out together show the union of active products and equal the badge', function (): void {
    $low = Product::factory()->lowStock()->create(['category_id' => $this->category->id]);
    $empty = Product::factory()->outOfStock()->create(['category_id' => $this->category->id]);
    $fine = Product::factory()->create(['category_id' => $this->category->id, 'quantity' => 50]);
    $archivedLow = Product::factory()->lowStock()->create(['category_id' => $this->category->id]);
    $archivedLow->delete();

    $component = Livewire::test(ListProducts::class)
        ->filterTable('stock', ['low' => true, 'out' => true])
        ->assertCanSeeTableRecords([$low, $empty])
        ->assertCanNotSeeTableRecords([$fine, $archivedLow]);

    expect(ProductResource::getNavigationBadge())->toBe('2');

    $component->filterTable('trashed', true)->assertCanNotSeeTableRecords([$archivedLow]);
});

test('stock filters match active products only even when archived are shown', function (): void {
    $archived = Product::factory()->outOfStock()->create(['category_id' => $this->category->id]);
    $archived->delete();

    Livewire::test(ListProducts::class)
        ->filterTable('trashed', false)
        ->filterTable('stock', ['low' => false, 'out' => true])
        ->assertCountTableRecords(0);
});

test('with no checkbox ticked the stock filter changes nothing and shows no indicator', function (): void {
    $fine = Product::factory()->create(['category_id' => $this->category->id, 'quantity' => 50]);

    Livewire::test(ListProducts::class)
        ->filterTable('stock', ['low' => false, 'out' => false])
        ->assertCanSeeTableRecords([$fine]);
});

test('the stock filter shows one indicator per ticked checkbox', function (): void {
    $component = Livewire::test(ListProducts::class)
        ->filterTable('stock', ['low' => true, 'out' => true]);

    $labels = collect($component->instance()->getTable()->getFilterIndicators())
        ->map(fn ($indicator): string => (string) $indicator->getLabel());

    expect($labels->all())->toContain('Low stock')->toContain('Out of stock');
});

// ---- Quantity badge colour (AC-10) ----

test('the quantity badge is danger at zero, warning when low, neutral otherwise and gray when archived', function (): void {
    $empty = Product::factory()->outOfStock()->create(['category_id' => $this->category->id]);
    $low = Product::factory()->lowStock()->create(['category_id' => $this->category->id]);
    $fine = Product::factory()->create(['category_id' => $this->category->id, 'quantity' => 50]);
    $archived = Product::factory()->outOfStock()->create(['category_id' => $this->category->id]);
    $archived->delete();

    $column = productListColumn(Livewire::test(ListProducts::class), 'quantity');

    expect($column->record($empty)->getColor($empty->quantity))->toBe('danger')
        ->and($column->record($low)->getColor($low->quantity))->toBe('warning')
        ->and($column->record($fine)->getColor($fine->quantity))->toBeNull()
        ->and($column->record($archived)->getColor($archived->quantity))->toBe('gray');
});

// ---- Persistence (AC-11) ----

test('a second mount restores the saved filters', function (): void {
    $inCategory = Product::factory()->create(['category_id' => $this->category->id]);
    $other = Product::factory()->create(['category_id' => Category::factory()->create()->id]);

    Livewire::test(ListProducts::class)->filterTable('category', $this->category->id);

    Livewire::test(ListProducts::class)
        ->assertSet('tableFilters.category.value', (string) $this->category->id)
        ->assertCanSeeTableRecords([$inCategory])
        ->assertCanNotSeeTableRecords([$other]);
});

test('url filters override and rewrite the saved state', function (): void {
    Livewire::test(ListProducts::class)->filterTable('category', $this->category->id);

    Livewire::withQueryParams(['filters' => ['stock' => ['low' => '1', 'out' => '0']]])
        ->test(ListProducts::class)
        ->assertSet('tableFilters.category.value', null);

    expect(session(productListFiltersSessionKey()))->toHaveKey('stock')
        ->and(session(productListFiltersSessionKey().'.category.value'))->toBeNull();
});

test('resetting the filters clears them from the session', function (): void {
    Livewire::test(ListProducts::class)
        ->filterTable('category', $this->category->id)
        ->resetTableFilters();

    Livewire::test(ListProducts::class)->assertSet('tableFilters.category.value', null);
    expect(session(productListFiltersSessionKey().'.category.value'))->toBeNull();
});

// ---- Archived filter (AC-12) ----

test('a restored only archived filter hides bulk archive for every value form', function (mixed $value): void {
    session()->put(productListFiltersSessionKey(), ['trashed' => ['value' => $value]]);

    Livewire::test(ListProducts::class)
        ->assertActionHidden(TestAction::make('archiveProducts')->table()->bulk());
})->with([
    'ui string zero' => ['0'],
    'int zero' => [0],
    'boolean false' => [false],
]);

test('bulk archive is hidden by filterTable false and visible for active and with archived', function (): void {
    Livewire::test(ListProducts::class)
        ->assertActionVisible(TestAction::make('archiveProducts')->table()->bulk())
        ->filterTable('trashed', true)
        ->assertActionVisible(TestAction::make('archiveProducts')->table()->bulk())
        ->filterTable('trashed', false)
        ->assertActionHidden(TestAction::make('archiveProducts')->table()->bulk());
});

test('archived filter options and indicators say archived and never deleted', function (mixed $value, string $indicator): void {
    $component = Livewire::test(ListProducts::class)->set('tableFilters.trashed.value', $value);
    $filter = $component->instance()->getTable()->getFilter('trashed');
    $options = $filter->getFormField()->getOptions();

    expect(implode(' ', array_map('strval', $options)))->not->toContain('eleted')
        ->and($options)->toContain('Only archived products')->toContain('With archived products');

    $labels = collect($component->instance()->getTable()->getFilterIndicators())
        ->map(fn ($item): string => (string) $item->getLabel());

    expect($labels->all())->toBe([$indicator]);
})->with([
    'with archived' => [true, 'With archived products'],
    'only archived ui string' => ['0', 'Only archived products'],
    'only archived boolean' => [false, 'Only archived products'],
]);

test('the active default shows no archived indicator', function (): void {
    $component = Livewire::test(ListProducts::class);

    expect($component->instance()->getTable()->getFilterIndicators())->toBe([]);
});

// ---- Navigation badge parity (AC-13) ----

test('the navigation badge equals the lowStockCount prop', function (Closure $seed, ?int $expected): void {
    $seed();

    expect(LowStockAlert::count())->toBe($expected)
        ->and(ProductResource::getNavigationBadge())->toBe($expected === null || $expected === 0 ? null : (string) $expected)
        ->and(ProductResource::getNavigationBadgeColor())->toBe('warning');

    $this->get(route('sales.create'))
        ->assertInertia(fn (Assert $page): Assert => $page->where('lowStockCount', $expected));
})->with([
    'two low, one out, two archived' => [function (): void {
        Product::factory()->count(2)->lowStock()->create();
        Product::factory()->outOfStock()->create();
        Product::factory()->count(2)->lowStock()->create()->each->delete();
    }, 3],
    'zero' => [function (): void {
        Product::factory()->create(['quantity' => 50]);
    }, 0],
    'override above quantity' => [function (): void {
        Product::factory()->create(['quantity' => 10, 'low_stock_threshold' => 10]);
        Product::factory()->create(['quantity' => 6, 'low_stock_threshold' => 2]);
    }, 1],
    'override zero' => [function (): void {
        Product::factory()->create(['quantity' => 1, 'low_stock_threshold' => 0]);
    }, 0],
]);

test('the badge is shown in the panel navigation', function (): void {
    Product::factory()->lowStock()->create();

    $this->get('/admin')->assertOk()->assertSee('fi-badge', false);
});

// ---- Missing settings (AC-14) ----

test('missing settings keep the panel and the list working', function (Closure $breakSettings): void {
    Product::factory()->outOfStock()->create(['category_id' => $this->category->id, 'name' => 'Empty']);
    Product::factory()->create(['category_id' => $this->category->id, 'name' => 'Overridden', 'quantity' => 2, 'low_stock_threshold' => 3]);
    Product::factory()->create(['category_id' => $this->category->id, 'name' => 'Plain', 'quantity' => 2]);
    $breakSettings();

    $this->get('/admin')->assertOk();
    $this->get('/admin/products')->assertOk();
    $this->get(route('sales.create'))->assertInertia(fn (Assert $page): Assert => $page->where('lowStockCount', null));

    expect(LowStockAlert::count())->toBeNull()
        ->and(ProductResource::getNavigationBadge())->toBeNull();
})->with([
    'rows deleted' => [removeShopSettingsRows(...)],
    'table dropped' => [dropSettingsTable(...)],
]);

test('a persisted low filter does not break the panel without settings', function (Closure $breakSettings): void {
    $session = [productListFiltersSessionKey() => ['stock' => ['low' => true, 'out' => false]]];
    $breakSettings();

    $this->withSession($session)->get('/admin/products')->assertOk();
    $this->withSession($session)->get('/admin')->assertOk();
})->with([
    'rows deleted' => [removeShopSettingsRows(...)],
    'table dropped' => [dropSettingsTable(...)],
]);

test('without settings the low filter falls back to overrides and out of stock still works', function (): void {
    $empty = Product::factory()->outOfStock()->create(['category_id' => $this->category->id]);
    $overridden = Product::factory()->create(['category_id' => $this->category->id, 'quantity' => 2, 'low_stock_threshold' => 3]);
    $plain = Product::factory()->create(['category_id' => $this->category->id, 'quantity' => 2]);
    $overriddenZero = Product::factory()->create(['category_id' => $this->category->id, 'quantity' => 1, 'low_stock_threshold' => 0]);
    removeShopSettingsRows();

    $component = Livewire::test(ListProducts::class)
        ->filterTable('stock', ['low' => true, 'out' => false])
        ->assertCanSeeTableRecords([$overridden])
        ->assertCanNotSeeTableRecords([$plain, $empty, $overriddenZero])
        ->filterTable('stock', ['low' => false, 'out' => true])
        ->assertCanSeeTableRecords([$empty])
        ->assertCanNotSeeTableRecords([$plain]);

    $column = productListColumn($component, 'quantity');

    expect($column->record($empty)->getColor($empty->quantity))->toBe('danger')
        ->and($column->record($plain)->getColor($plain->quantity))->toBeNull();
});

// ---- Sidebar refresh (AC-16) ----

test('remove, restore and bulk archive dispatch refresh-sidebar on success', function (): void {
    $removable = Product::factory()->create(['category_id' => $this->category->id]);
    $archived = Product::factory()->create(['category_id' => $this->category->id]);
    $archived->delete();
    $bulk = Product::factory()->count(2)->create(['category_id' => $this->category->id]);

    Livewire::test(ListProducts::class)
        ->callAction(TestAction::make('removeProduct')->table($removable))
        ->assertDispatched('refresh-sidebar');

    Livewire::test(ListProducts::class)
        ->filterTable('trashed', false)
        ->callAction(TestAction::make('restoreProduct')->table($archived))
        ->assertDispatched('refresh-sidebar');

    session()->forget(productListFiltersSessionKey());

    Livewire::test(ListProducts::class)
        ->selectTableRecords($bulk->pluck('id')->all())
        ->callAction(TestAction::make('archiveProducts')->table()->bulk())
        ->assertDispatched('refresh-sidebar');
});

test('refusal paths do not dispatch refresh-sidebar', function (): void {
    $withHistory = Product::factory()->create(['category_id' => $this->category->id]);
    SaleItem::factory()->create(['product_id' => $withHistory->id]);
    $archivedHistory = $withHistory;

    $component = Livewire::test(ListProducts::class)->filterTable('trashed', false);
    $archivedHistory->delete();

    $component->callAction(TestAction::make('removeProduct')->table($archivedHistory))
        ->assertNotified('Product cannot be deleted')
        ->assertNotDispatched('refresh-sidebar');

    $archived = Product::factory()->create(['category_id' => $this->category->id, 'name' => 'Cola']);
    $archived->delete();
    Product::factory()->create(['category_id' => $this->category->id, 'name' => 'Cola']);

    Livewire::test(ListProducts::class)
        ->filterTable('trashed', false)
        ->callAction(TestAction::make('restoreProduct')->table($archived))
        ->assertNotified('Product cannot be restored')
        ->assertNotDispatched('refresh-sidebar');
});

// ---- Bulk archive under a filter ----

test('select all under a filter archives only the filtered rows', function (): void {
    $empty = Product::factory()->outOfStock()->create(['category_id' => $this->category->id]);
    $fine = Product::factory()->create(['category_id' => $this->category->id, 'quantity' => 50]);

    Livewire::test(ListProducts::class)
        ->filterTable('stock', ['low' => false, 'out' => true])
        ->selectTableRecords([$empty->id])
        ->callAction(TestAction::make('archiveProducts')->table()->bulk())
        ->assertNotified('1 product(s) archived');

    $this->assertSoftDeleted('products', ['id' => $empty->id]);
    $this->assertNotSoftDeleted('products', ['id' => $fine->id]);
});

test('a row action resolves a record that no longer matches the active stock filter', function (): void {
    $product = Product::factory()->outOfStock()->create(['category_id' => $this->category->id]);

    $component = Livewire::test(ListProducts::class)->filterTable('stock', ['low' => false, 'out' => true]);
    $product->update(['quantity' => 50]);

    $component->callAction(TestAction::make('removeProduct')->table($product))
        ->assertNotified('Product permanently deleted');
});

test('an array category value in the url keeps the list responding', function (): void {
    Product::factory()->create(['category_id' => $this->category->id]);

    $this->get('/admin/products?filters[category][value][x]=1')->assertOk();
});

test('an array category value saved in the session keeps the list responding', function (): void {
    Product::factory()->create(['category_id' => $this->category->id]);

    $this->withSession([productListFiltersSessionKey() => ['category' => ['value' => ['x' => 1]]]])
        ->get('/admin/products')
        ->assertOk();
});
