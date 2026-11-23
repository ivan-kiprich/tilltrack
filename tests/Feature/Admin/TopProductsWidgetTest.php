<?php

declare(strict_types=1);

use App\Enums\DateRangePreset;
use App\Filament\Widgets\TopProductsWidget;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleRefund;
use App\Models\User;
use App\Settings\ShopSettings;
use Carbon\CarbonImmutable;
use Database\Factories\SaleRefundItemFactory;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    $this->owner = User::factory()->owner()->create();
    $this->actingAs($this->owner);
    topProductsSettings('UTC');
    $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00:00', 'UTC'));
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

function topProductsSettings(string $timezone): void
{
    $settings = app(ShopSettings::class);
    $settings->timezone = $timezone;
    $settings->currency = 'USD';
    $settings->save();
    app()->forgetInstance(ShopSettings::class);
}

/**
 * Create a one-line sale of the given product; returns the sale and its item.
 *
 * @return array{0: Sale, 1: SaleItem}
 */
function topProductsSale(Product $product, string $soldAtUtc, int $quantity, string $price = '10.00', string $cost = '4.00', bool $voided = false): array
{
    $factory = Sale::factory()->soldAt(CarbonImmutable::parse($soldAtUtc, 'UTC'));

    if ($voided) {
        $factory = $factory->voided();
    }

    $sale = $factory->create(['user_id' => test()->owner->id]);
    $item = SaleItem::factory()->create([
        'sale_id' => $sale->id,
        'product_id' => $product->id,
        'quantity' => $quantity,
        'unit_price' => $price,
        'unit_cost' => $cost,
    ]);
    $sale->forceFill(['total_amount' => $item->line_total, 'total_cost' => $item->line_cost])->save();

    return [$sale, $item];
}

function topProductsRefund(Sale $sale, SaleItem $item, int $quantity, string $refundedAtUtc): void
{
    $refund = SaleRefund::factory()->create([
        'sale_id' => $sale->id,
        'refunded_at' => CarbonImmutable::parse($refundedAtUtc, 'UTC'),
    ]);
    $line = SaleRefundItemFactory::new()->create([
        'sale_refund_id' => $refund->id,
        'sale_item_id' => $item->id,
        'quantity' => $quantity,
    ]);
    $refund->forceFill(['amount' => $line->amount, 'cost_amount' => $line->cost_amount])->save();
}

test('lists products by net quantity with formatted figures', function (): void {
    [$a, $b, $c] = [Product::factory()->create(['name' => 'Alpha']), Product::factory()->create(['name' => 'Bravo']), Product::factory()->create(['name' => 'Charlie'])];
    topProductsSale($a, '2026-03-10 08:00:00', 5);
    topProductsSale($b, '2026-03-10 09:00:00', 8, '12.50', '5.00');
    topProductsSale($c, '2026-03-10 10:00:00', 2);

    Livewire::test(TopProductsWidget::class)
        ->assertCanSeeTableRecords([$b->id, $a->id, $c->id], inOrder: true)
        ->assertSee('Top-selling products')
        ->assertSeeInOrder(['Bravo', '8', '$100.00', '$60.00']);
});

test('shows at most 10 products', function (): void {
    $products = collect(range(1, 11))->map(fn (int $n): Product => Product::factory()->create());

    foreach ($products as $index => $product) {
        topProductsSale($product, '2026-03-10 08:00:00', 20 - $index);
    }

    $component = Livewire::test(TopProductsWidget::class)
        ->assertCanNotSeeTableRecords([$products->last()->id]);

    expect($component->instance()->getTableRecords())->toHaveCount(10);
});

test('the period filter defaults to the last 7 days and switches instantly', function (): void {
    $today = Product::factory()->create();
    $week = Product::factory()->create();
    $month = Product::factory()->create();
    topProductsSale($today, '2026-03-10 08:00:00', 1);
    topProductsSale($week, '2026-03-05 08:00:00', 4);
    topProductsSale($month, '2026-03-01 08:00:00', 9);
    topProductsSale($month, '2026-02-28 23:59:59', 50);

    Livewire::test(TopProductsWidget::class)
        ->assertCanSeeTableRecords([$week->id, $today->id], inOrder: true)
        ->assertCanNotSeeTableRecords([$month->id])
        ->filterTable('period', 'today')
        ->assertCanSeeTableRecords([$today->id])
        ->assertCanNotSeeTableRecords([$week->id, $month->id])
        ->filterTable('period', 'this_month')
        ->assertCanSeeTableRecords([$month->id, $week->id, $today->id], inOrder: true)
        ->removeTableFilter('period')
        ->assertCanNotSeeTableRecords([$month->id]);
});

test('last 7 days uses shop-local calendar days', function (): void {
    topProductsSettings('Europe/Kyiv');
    $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00:00', 'Europe/Kyiv'));
    $included = Product::factory()->create();
    $excluded = Product::factory()->create();
    $late = Product::factory()->create();
    topProductsSale($included, CarbonImmutable::parse('2026-03-04 00:00:00', 'Europe/Kyiv')->utc()->toDateTimeString(), 1);
    topProductsSale($excluded, CarbonImmutable::parse('2026-03-03 23:59:59', 'Europe/Kyiv')->utc()->toDateTimeString(), 1);
    topProductsSale($late, CarbonImmutable::parse('2026-03-10 23:59:59', 'Europe/Kyiv')->utc()->toDateTimeString(), 1);

    Livewire::test(TopProductsWidget::class)
        ->assertCanSeeTableRecords([$included->id, $late->id])
        ->assertCanNotSeeTableRecords([$excluded->id]);
});

test('tampered filter state falls back to the default period', function (mixed $value): void {
    $recent = Product::factory()->create();
    $old = Product::factory()->create();
    topProductsSale($recent, '2026-03-05 08:00:00', 2);
    topProductsSale($old, '2026-03-01 08:00:00', 2);

    Livewire::test(TopProductsWidget::class)
        ->set('tableFilters.period.value', $value)
        ->assertOk()
        ->assertCanSeeTableRecords([$recent->id])
        ->assertCanNotSeeTableRecords([$old->id]);
})->with([
    'custom' => ['custom'],
    'yesterday' => ['yesterday'],
    'this week' => ['this_week'],
    'unknown' => ['nope'],
    'null' => [null],
    'int' => [123],
]);

test('the period resolver never throws on malformed state', function (mixed $filters): void {
    $resolver = new ReflectionMethod(TopProductsWidget::class, 'period');

    expect($resolver->invoke(null, $filters))->toBe(DateRangePreset::Last7Days);
})->with([
    'null' => [null],
    'scalar filters' => ['today'],
    'scalar period' => [['period' => 'today']],
    'array value' => [['period' => ['value' => ['today']]]],
    'custom' => [['period' => ['value' => 'custom']]],
    'int value' => [['period' => ['value' => 5]]],
]);

test('voided sales and refunds are excluded from the ranking', function (): void {
    $partial = Product::factory()->create();
    $full = Product::factory()->create();
    $voided = Product::factory()->create();
    [$sale, $item] = topProductsSale($partial, '2026-03-10 08:00:00', 5);
    topProductsRefund($sale, $item, 2, '2026-03-10 09:00:00');
    [$fullSale, $fullItem] = topProductsSale($full, '2026-03-10 08:00:00', 3);
    topProductsRefund($fullSale, $fullItem, 3, '2026-03-10 09:00:00');
    topProductsSale($voided, '2026-03-10 08:00:00', 7, voided: true);

    Livewire::test(TopProductsWidget::class)
        ->assertCanSeeTableRecords([$partial->id])
        ->assertCanNotSeeTableRecords([$full->id, $voided->id])
        ->assertSeeInOrder([$partial->name, '3']);
});

test('product names are escaped', function (): void {
    topProductsSale(Product::factory()->create(['name' => '<script>alert(1)</script>']), '2026-03-10 08:00:00', 1);

    Livewire::test(TopProductsWidget::class)
        ->assertSee('<script>alert(1)</script>')
        ->assertDontSeeHtml('<script>alert(1)</script>');
});

test('shows an empty state without sales', function (): void {
    Livewire::test(TopProductsWidget::class)->assertSee('No sales in this period');
});

test('only an active owner can view the widget', function (?string $role, bool $active, bool $allowed): void {
    $factory = User::factory();
    $factory = match ($role) {
        'owner' => $factory->owner(),
        'staff' => $factory->staff(),
        default => $factory,
    };
    $this->actingAs($active ? $factory->create() : $factory->inactive()->create());

    expect(TopProductsWidget::canView())->toBe($allowed);
})->with([
    'active owner' => ['owner', true, true],
    'staff' => ['staff', true, false],
    'no role' => [null, true, false],
    'inactive owner' => ['owner', false, false],
]);

test('a guest cannot view the widget', function (): void {
    auth()->logout();

    expect(TopProductsWidget::canView())->toBeFalse();
});

test('staff cannot mount the widget', function (): void {
    $this->actingAs(User::factory()->staff()->create());

    Livewire::test(TopProductsWidget::class)->assertForbidden();
});

test('the widget re-checks access on a later update', function (): void {
    $component = Livewire::test(TopProductsWidget::class)->assertOk();

    $this->actingAs(User::factory()->staff()->create());

    $component->call('$refresh')->assertForbidden();
});

test('a deactivated owner is forbidden on the next refresh', function (): void {
    $component = Livewire::test(TopProductsWidget::class)->assertOk();

    $this->owner->forceFill(['is_active' => false])->save();

    $component->call('$refresh')->assertForbidden();
});

test('the data path aborts 403 for anyone but an active owner', function (string $role, bool $active): void {
    $factory = $role === 'owner' ? User::factory()->owner() : User::factory()->staff();
    $this->actingAs($active ? $factory->create() : $factory->inactive()->create());

    $topProducts = new ReflectionMethod(TopProductsWidget::class, 'topProducts');

    try {
        $topProducts->invoke(new TopProductsWidget, null);
        $this->fail('Expected a 403 abort.');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(403);
    }
})->with([
    'staff' => ['staff', true],
    'inactive owner' => ['owner', false],
]);

test('the widget sorts second and polls every 60 seconds', function (): void {
    expect(TopProductsWidget::getSort())->toBe(2);

    $component = Livewire::test(TopProductsWidget::class);

    expect($component->instance()->getTable()->getPollingInterval())->toBe('60s');
});
