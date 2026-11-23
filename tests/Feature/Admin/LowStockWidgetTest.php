<?php

declare(strict_types=1);

use App\Filament\Pages\ReceiveStock;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Widgets\LowStockWidget;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Settings\ShopSettings;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Repeater;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    $this->undoRepeaterFake = Repeater::fake();
    $this->owner = User::factory()->owner()->create();
    $this->actingAs($this->owner);
    $this->category = Category::factory()->create(['name' => 'Drinks']);
    lowStockWidgetThreshold(5);
});

afterEach(function (): void {
    ($this->undoRepeaterFake)();
});

function lowStockWidgetThreshold(int $threshold): void
{
    $settings = app(ShopSettings::class);
    $settings->low_stock_threshold = $threshold;
    $settings->save();
    app()->forgetInstance(ShopSettings::class);
}

function lowStockWidgetRemoveSettings(): void
{
    DB::table('settings')->where('group', 'shop')->delete();
    app()->forgetInstance(ShopSettings::class);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function lowStockWidgetProduct(string $name, int $quantity, array $attributes = []): Product
{
    return Product::factory()->create([
        'name' => $name,
        'quantity' => $quantity,
        'category_id' => test()->category->id,
    ] + $attributes);
}

test('lists only low and out of stock products ordered by quantity ascending', function (): void {
    $tieB = lowStockWidgetProduct('Tie B', 3);
    $tieA = lowStockWidgetProduct('Tie A', 3);
    $out = lowStockWidgetProduct('Out', 0);
    $atThreshold = lowStockWidgetProduct('At threshold', 5);
    $above = lowStockWidgetProduct('Above', 6);
    $archived = lowStockWidgetProduct('Archived', 0);
    $archived->delete();
    $ownLow = lowStockWidgetProduct('Own low', 15, ['low_stock_threshold' => 20]);
    $ownHigh = lowStockWidgetProduct('Own high', 3, ['low_stock_threshold' => 2]);

    Livewire::test(LowStockWidget::class)
        ->assertCanSeeTableRecords([$out, $tieA, $tieB, $atThreshold, $ownLow], inOrder: true)
        ->assertCanNotSeeTableRecords([$above, $archived, $ownHigh]);
});

test('changing the global threshold changes the list but not products with an override', function (): void {
    $plain = lowStockWidgetProduct('Plain', 8);
    $overridden = lowStockWidgetProduct('Overridden', 8, ['low_stock_threshold' => 10]);
    $lower = lowStockWidgetProduct('Lower', 4, ['low_stock_threshold' => 2]);

    Livewire::test(LowStockWidget::class)
        ->assertCanSeeTableRecords([$overridden])
        ->assertCanNotSeeTableRecords([$plain, $lower]);

    lowStockWidgetThreshold(10);

    Livewire::test(LowStockWidget::class)
        ->assertCanSeeTableRecords([$plain, $overridden])
        ->assertCanNotSeeTableRecords([$lower]);

    lowStockWidgetThreshold(3);

    Livewire::test(LowStockWidget::class)
        ->assertCanSeeTableRecords([$overridden])
        ->assertCanNotSeeTableRecords([$plain, $lower]);
});

test('the receive stock action links to the page and receiving drops the product off the list', function (): void {
    $product = lowStockWidgetProduct('Cola', 3);

    Livewire::test(LowStockWidget::class)
        ->assertCanSeeTableRecords([$product])
        ->assertActionHasUrl(TestAction::make('receiveStock')->table($product), ReceiveStock::getUrl(['product' => $product->id]));

    $receive = fn (int $quantity) => Livewire::test(ReceiveStock::class, ['product' => $product->id])
        ->fillForm(['lines' => ['r1' => ['product_id' => $product->id, 'quantity' => $quantity, 'purchase_price' => null]]])
        ->call('save')
        ->assertHasNoFormErrors();

    $receive(2);
    expect($product->fresh()->quantity)->toBe(5);
    Livewire::test(LowStockWidget::class)->assertCanSeeTableRecords([$product]);

    $receive(1);
    expect($product->fresh()->quantity)->toBe(6);
    Livewire::test(LowStockWidget::class)->assertCanNotSeeTableRecords([$product]);
});

test('shows at most the 10 lowest products', function (): void {
    foreach (range(0, 11) as $quantity) {
        lowStockWidgetProduct("Product {$quantity}", $quantity, ['low_stock_threshold' => 20]);
    }

    $records = Livewire::test(LowStockWidget::class)->instance()->getTableRecords();

    expect($records)->toHaveCount(10)
        ->and($records->pluck('quantity')->all())->toBe(range(0, 9));
});

test('the view all link opens the product list filtered to low and out of stock', function (): void {
    foreach (range(0, 11) as $quantity) {
        lowStockWidgetProduct("Product {$quantity}", $quantity, ['low_stock_threshold' => 20]);
    }
    $fine = lowStockWidgetProduct('Fine', 50);

    Livewire::test(LowStockWidget::class)
        ->assertActionHasUrl(TestAction::make('viewAll')->table(), LowStockWidget::viewAllUrl());

    parse_str((string) parse_url(LowStockWidget::viewAllUrl(), PHP_URL_QUERY), $query);

    $list = Livewire::withQueryParams($query)->test(ListProducts::class);

    $records = $list->instance()->getTableRecords();

    expect($records->total())->toBe(12)
        ->and($records->pluck('quantity')->all())->toBe(range(0, $records->count() - 1))
        ->and($records->contains($fine))->toBeFalse();
});

test('shows an empty state when nothing is low', function (): void {
    lowStockWidgetProduct('Fine', 50);

    Livewire::test(LowStockWidget::class)->assertSee('All products are above their low-stock threshold');
});

test('degrades without shop settings instead of failing', function (): void {
    $out = lowStockWidgetProduct('Out', 0);
    $override = lowStockWidgetProduct('Override', 3, ['low_stock_threshold' => 4]);
    $globalOnly = lowStockWidgetProduct('Global only', 3);
    lowStockWidgetRemoveSettings();

    Livewire::test(LowStockWidget::class)
        ->assertOk()
        ->assertCanSeeTableRecords([$out, $override], inOrder: true)
        ->assertCanNotSeeTableRecords([$globalOnly])
        ->assertSee('—');
});

test('says the global threshold could not be read instead of the all-clear text', function (): void {
    lowStockWidgetProduct('Global only', 3);
    lowStockWidgetRemoveSettings();

    Livewire::test(LowStockWidget::class)
        ->assertSee('The global low-stock threshold could not be read')
        ->assertSee('Only out-of-stock products and products with their own threshold are checked')
        ->assertSee('No out-of-stock products or products with their own threshold are low')
        ->assertDontSee('All products are above their low-stock threshold');
});

test('does not load price attributes on the widget records', function (): void {
    lowStockWidgetProduct('Out', 0);

    $record = Livewire::test(LowStockWidget::class)->instance()->getTableRecords()->first();

    expect($record->getAttributes())->not->toHaveKeys(['purchase_price', 'selling_price'])
        ->and($record->relationLoaded('category'))->toBeTrue();
});

test('product names are escaped', function (): void {
    lowStockWidgetProduct('<script>alert(1)</script>', 0);

    Livewire::test(LowStockWidget::class)
        ->assertSee('<script>alert(1)</script>')
        ->assertDontSeeHtml('<script>alert(1)</script>');
});

test('only an active owner can view the widget', function (?string $role, bool $active, bool $allowed): void {
    $factory = User::factory();
    $factory = match ($role) {
        'owner' => $factory->owner(),
        'staff' => $factory->staff(),
        default => $factory,
    };
    $this->actingAs($active ? $factory->create() : $factory->inactive()->create());

    expect(LowStockWidget::canView())->toBe($allowed);
})->with([
    'active owner' => ['owner', true, true],
    'staff' => ['staff', true, false],
    'no role' => [null, true, false],
    'inactive owner' => ['owner', false, false],
]);

test('a guest cannot view the widget', function (): void {
    auth()->logout();

    expect(LowStockWidget::canView())->toBeFalse();
});

test('staff cannot mount the widget', function (): void {
    $this->actingAs(User::factory()->staff()->create());

    Livewire::test(LowStockWidget::class)->assertForbidden();
});

test('the widget re-checks access on a later update', function (): void {
    $component = Livewire::test(LowStockWidget::class)->assertOk();

    $this->actingAs(User::factory()->staff()->create());

    $component->call('$refresh')->assertForbidden();
});

test('a deactivated owner is forbidden on the next refresh', function (): void {
    $component = Livewire::test(LowStockWidget::class)->assertOk();

    $this->owner->forceFill(['is_active' => false])->save();

    $component->call('$refresh')->assertForbidden();
});

test('the data path aborts 403 for anyone but an active owner', function (string $role, bool $active): void {
    $factory = $role === 'owner' ? User::factory()->owner() : User::factory()->staff();
    $this->actingAs($active ? $factory->create() : $factory->inactive()->create());

    $query = new ReflectionMethod(LowStockWidget::class, 'lowStockQuery');

    try {
        $query->invoke(new LowStockWidget);
        $this->fail('Expected a 403 abort.');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(403);
    }
})->with([
    'staff' => ['staff', true],
    'inactive owner' => ['owner', false],
]);

test('the widget sorts third, is half width, lazy and polls every 60 seconds', function (): void {
    expect(LowStockWidget::getSort())->toBe(3);

    $component = Livewire::test(LowStockWidget::class);

    expect($component->instance()->getTable()->getPollingInterval())->toBe('60s')
        ->and($component->instance()->isLazy())->toBeTrue()
        ->and($component->instance()->getColumnSpan())->toBe(1);
});

test('tampered table sort state does not change the order', function (): void {
    $low = lowStockWidgetProduct('Low', 1);
    $out = lowStockWidgetProduct('Out', 0);

    Livewire::test(LowStockWidget::class)
        ->set('tableSort', 'purchase_price:desc')
        ->assertCanSeeTableRecords([$out, $low], inOrder: true);
});
