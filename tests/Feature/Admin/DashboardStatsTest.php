<?php

declare(strict_types=1);

use App\Enums\DateRangePreset;
use App\Filament\Widgets\TodaySummaryWidget;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleRefund;
use App\Models\User;
use App\Services\SalesReport;
use App\Settings\ShopSettings;
use App\Support\Money;
use App\Support\ShopPeriod;
use Carbon\CarbonImmutable;
use Database\Factories\SaleRefundItemFactory;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->owner = User::factory()->owner()->create();
    $this->actingAs($this->owner);
    dashboardStatsSettings(['timezone' => 'UTC', 'currency' => 'USD']);
    $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00:00', 'UTC'));
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

/**
 * @param  array<string, string>  $values
 */
function dashboardStatsSettings(array $values): void
{
    $settings = app(ShopSettings::class);

    foreach ($values as $key => $value) {
        $settings->{$key} = $value;
    }

    $settings->save();
    app()->forgetInstance(ShopSettings::class);
}

/**
 * Create a sale whose totals equal its line sums.
 *
 * @param  list<array{0: int, 1: string, 2: string}>  $lines  Quantity, unit price, unit cost.
 */
function dashboardStatsSale(string $soldAtUtc, array $lines, bool $voided = false): Sale
{
    $factory = Sale::factory()->soldAt(CarbonImmutable::parse($soldAtUtc, 'UTC'));

    if ($voided) {
        $factory = $factory->voided();
    }

    $sale = $factory->create(['user_id' => test()->owner->id]);
    $product = Product::factory()->create();
    $total = 0;
    $cost = 0;

    foreach ($lines as [$quantity, $price, $unitCost]) {
        $item = SaleItem::factory()->create([
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'quantity' => $quantity,
            'unit_price' => $price,
            'unit_cost' => $unitCost,
        ]);
        $total += Money::toCents($item->line_total);
        $cost += Money::toCents($item->line_cost);
    }

    $sale->forceFill(['total_amount' => Money::fromCents($total), 'total_cost' => Money::fromCents($cost)])->save();

    return $sale;
}

/**
 * @param  array<int, int>  $quantitiesBySaleItemId
 */
function dashboardStatsRefund(Sale $sale, array $quantitiesBySaleItemId, string $refundedAtUtc): SaleRefund
{
    $refund = SaleRefund::factory()->create([
        'sale_id' => $sale->id,
        'refunded_at' => CarbonImmutable::parse($refundedAtUtc, 'UTC'),
    ]);
    $amount = 0;
    $cost = 0;

    foreach ($quantitiesBySaleItemId as $saleItemId => $quantity) {
        $line = SaleRefundItemFactory::new()->create([
            'sale_refund_id' => $refund->id,
            'sale_item_id' => $saleItemId,
            'quantity' => $quantity,
        ]);
        $amount += Money::toCents($line->amount);
        $cost += Money::toCents($line->cost_amount);
    }

    $refund->forceFill(['amount' => Money::fromCents($amount), 'cost_amount' => Money::fromCents($cost)])->save();

    return $refund;
}

test('shows today totals in order and ignores voided sales', function (): void {
    dashboardStatsSale('2026-03-10 08:00:00', [[2, '10.00', '6.00']]);
    dashboardStatsSale('2026-03-10 09:00:00', [[3, '3.3333', '2.00']]);
    dashboardStatsSale('2026-03-10 10:00:00', [[9, '10.00', '1.00']], voided: true);

    $totals = app(SalesReport::class)->summary(
        ShopPeriod::periodForPreset(DateRangePreset::Today)
    );

    Livewire::test(TodaySummaryWidget::class)
        ->assertSeeInOrder([
            'Revenue', '$'.number_format((float) $totals['revenue'], 2),
            'Profit', '$'.number_format((float) $totals['profit'], 2),
            'Sales', '2',
            'Items sold', (string) $totals['items_sold'],
        ]);

    expect($totals['sales_count'])->toBe(2);
});

test('a refund made today of an older sale reduces today', function (): void {
    $sale = dashboardStatsSale('2026-03-03 10:00:00', [[4, '10.00', '6.00']]);
    dashboardStatsSale('2026-03-10 08:00:00', [[5, '10.00', '6.00']]);
    dashboardStatsRefund($sale, [$sale->items()->first()->id => 1], '2026-03-10 09:00:00');

    Livewire::test(TodaySummaryWidget::class)
        ->assertSeeInOrder(['Revenue', '$40.00', 'Profit', '$16.00', 'Sales', '1', 'Items sold', '4']);
});

test('no sales on either day shows zeros and same as yesterday', function (): void {
    Livewire::test(TodaySummaryWidget::class)
        ->assertSeeInOrder(['Revenue', '$0.00', 'Profit', '$0.00', 'Sales', '0', 'Items sold', '0'])
        ->assertSee('Same as yesterday')
        ->assertDontSee('No sales yesterday')
        ->assertDontSee('vs yesterday');
});

test('shows rounded percent change against yesterday', function (): void {
    dashboardStatsSale('2026-03-09 10:00:00', [[1, '100.00', '50.00']]);
    dashboardStatsSale('2026-03-09 11:00:00', [[1, '0.00', '0.00']]);
    dashboardStatsSale('2026-03-09 12:00:00', [[1, '0.00', '0.00']]);
    dashboardStatsSale('2026-03-10 10:00:00', [[1, '112.00', '50.00']]);
    dashboardStatsSale('2026-03-10 11:00:00', [[2, '0.00', '0.00']]);

    Livewire::test(TodaySummaryWidget::class)
        ->assertSee('+12% vs yesterday')
        ->assertSee('-33% vs yesterday')
        ->assertSee('Same as yesterday');
});

test('a change that rounds to zero percent shows a neutral label', function (): void {
    dashboardStatsSale('2026-03-09 10:00:00', [[1, '1000.00', '500.00']]);
    dashboardStatsSale('2026-03-10 10:00:00', [[1, '1000.01', '500.00']]);

    Livewire::test(TodaySummaryWidget::class)
        ->assertSee('0% vs yesterday')
        ->assertDontSee('+0%', false)
        ->assertDontSee('-0%', false);
});

test('a zero baseline without sales shows no sales yesterday and no percent', function (): void {
    dashboardStatsSale('2026-03-10 10:00:00', [[2, '10.00', '6.00']]);

    Livewire::test(TodaySummaryWidget::class)
        ->assertSee('No sales yesterday')
        ->assertDontSee('% vs yesterday');
});

test('a zero baseline on a day with sales shows the yesterday value instead of a percent', function (): void {
    $sale = dashboardStatsSale('2026-03-09 10:00:00', [[2, '10.00', '6.00']]);
    dashboardStatsRefund($sale, [$sale->items()->first()->id => 2], '2026-03-09 11:00:00');
    dashboardStatsSale('2026-03-10 10:00:00', [[2, '10.00', '6.00']]);

    Livewire::test(TodaySummaryWidget::class)
        ->assertSee('Yesterday: $0.00')
        ->assertSee('Yesterday: 0')
        ->assertDontSee('No sales yesterday')
        ->assertDontSee('% vs yesterday');
});

test('a negative baseline shows the yesterday value without error', function (): void {
    $sale = dashboardStatsSale('2026-03-05 10:00:00', [[2, '10.00', '6.00']]);
    dashboardStatsRefund($sale, [$sale->items()->first()->id => 1], '2026-03-09 11:00:00');
    dashboardStatsSale('2026-03-10 10:00:00', [[2, '10.00', '6.00']]);

    Livewire::test(TodaySummaryWidget::class)
        ->assertSee('Yesterday: -$10.00')
        ->assertSee('Yesterday: -$4.00')
        ->assertDontSee('% vs yesterday');
});

test('periods follow the shop timezone', function (): void {
    dashboardStatsSettings(['timezone' => 'Europe/Kyiv']);
    $this->travelTo(CarbonImmutable::parse('2026-03-10 07:00:00', 'UTC'));
    dashboardStatsSale('2026-03-09 21:30:00', [[1, '10.00', '6.00']]);

    Livewire::test(TodaySummaryWidget::class)
        ->assertSeeInOrder(['Revenue', '$0.00'])
        ->assertSee('-100% vs yesterday')
        ->assertDontSee('Same as yesterday');
});

test('a refresh after shop-local midnight shows the new day', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-03-10 23:30:00', 'UTC'));
    dashboardStatsSale('2026-03-10 23:00:00', [[1, '25.00', '10.00']]);
    dashboardStatsSale('2026-03-11 00:10:00', [[1, '7.00', '3.00']]);

    $component = Livewire::test(TodaySummaryWidget::class)->assertSee('$25.00');

    $this->travelTo(CarbonImmutable::parse('2026-03-11 00:30:00', 'UTC'));

    $component->call('$refresh')
        ->assertSee('$7.00')
        ->assertDontSee('$25.00', false)
        ->assertSee('-72% vs yesterday');
});

test('only an active owner can view the widget', function (?string $role, bool $active, bool $allowed): void {
    $factory = User::factory();
    $factory = match ($role) {
        'owner' => $factory->owner(),
        'staff' => $factory->staff(),
        default => $factory,
    };
    $user = $active ? $factory->create() : $factory->inactive()->create();

    $this->actingAs($user);

    expect(TodaySummaryWidget::canView())->toBe($allowed);
})->with([
    'active owner' => ['owner', true, true],
    'staff' => ['staff', true, false],
    'no role' => [null, true, false],
    'inactive owner' => ['owner', false, false],
]);

test('staff cannot mount the widget', function (): void {
    $this->actingAs(User::factory()->staff()->create());

    Livewire::test(TodaySummaryWidget::class)->assertForbidden();
});

test('an unloaded placeholder replayed by staff is forbidden', function (): void {
    $component = Livewire::test(TodaySummaryWidget::class, ['lazy' => true])
        ->assertDontSee('Revenue');

    $this->actingAs(User::factory()->staff()->create());

    $component->call('$refresh')->assertForbidden();
});

test('the widget re-checks access on a later update', function (): void {
    $component = Livewire::test(TodaySummaryWidget::class)->assertOk();

    $this->actingAs(User::factory()->staff()->create());

    $component->call('$refresh')->assertForbidden();
});

test('a deactivated owner is forbidden on the next refresh', function (): void {
    $component = Livewire::test(TodaySummaryWidget::class)->assertOk();

    $this->owner->forceFill(['is_active' => false])->save();

    $component->call('$refresh')->assertForbidden();
});

test('the dashboard renders the widget as owner with sort 1 and 60s polling', function (): void {
    $this->get('/admin')->assertOk()->assertSeeLivewire(TodaySummaryWidget::class);

    $polling = new ReflectionProperty(TodaySummaryWidget::class, 'pollingInterval');

    expect($polling->getValue(app(TodaySummaryWidget::class)))->toBe('60s')
        ->and(TodaySummaryWidget::getSort())->toBe(1);
});
