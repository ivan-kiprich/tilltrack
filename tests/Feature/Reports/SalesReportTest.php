<?php

declare(strict_types=1);

use App\Actions\Sales\RefundSale;
use App\Enums\DateRangePreset;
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
use Carbon\CarbonPeriod;
use Database\Factories\SaleRefundItemFactory;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->owner = User::factory()->owner()->create();
    $this->actingAs($this->owner);
    reportTimezone('UTC');
    $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00:00', 'UTC'));
    $this->report = app(SalesReport::class);
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

function reportTimezone(string $timezone): void
{
    $settings = app(ShopSettings::class);
    $settings->timezone = $timezone;
    $settings->save();
    app()->forgetInstance(ShopSettings::class);
}

function reportProduct(string $name = 'Widget', string $price = '10.00', string $cost = '6.00'): Product
{
    return Product::factory()->create(['name' => $name, 'selling_price' => $price, 'purchase_price' => $cost]);
}

/**
 * Create a sale whose totals are the exact sums of its lines.
 *
 * @param  list<array{0: Product, 1: int, 2: string, 3: string}>  $lines  Product, quantity, unit price, unit cost.
 * @param  array<string, mixed>  $attributes
 */
function reportSale(string $soldAtUtc, array $lines, array $attributes = []): Sale
{
    $factory = Sale::factory()->soldAt(CarbonImmutable::parse($soldAtUtc, 'UTC'));

    if (($attributes['status'] ?? null) === null && ($attributes['voided'] ?? false)) {
        $factory = $factory->voided();
    }

    unset($attributes['voided']);

    $sale = $factory->create(array_merge(['user_id' => test()->owner->id], $attributes));
    $total = 0;
    $cost = 0;

    foreach ($lines as [$product, $quantity, $price, $unitCost]) {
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
 * Create a refund whose header equals the sum of its lines.
 *
 * @param  array<int, int>  $quantitiesBySaleItemId
 */
function reportRefund(Sale $sale, array $quantitiesBySaleItemId, string $refundedAtUtc): SaleRefund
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

function reportPeriod(DateRangePreset $preset): CarbonPeriod
{
    return ShopPeriod::periodForPreset($preset);
}

test('revenue and profit are summed across several sales', function (): void {
    $product = reportProduct();
    reportSale('2026-03-10 08:00:00', [[$product, 2, '10.00', '6.00']]);
    reportSale('2026-03-10 09:00:00', [[$product, 1, '30.00', '18.00']]);
    reportSale('2026-03-10 11:00:00', [[$product, 3, '50.00', '30.00']]);
    reportSale('2026-03-09 11:00:00', [[$product, 9, '99.00', '1.00']]);

    $period = reportPeriod(DateRangePreset::Today);

    DB::enableQueryLog();
    $summary = $this->report->summary($period);
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($summary)->toBe(['revenue' => '200.00', 'profit' => '80.00', 'sales_count' => 3, 'items_sold' => 6])
        ->and($queries)->toBe(4);
});

test('voided sales are excluded', function (): void {
    $kept = reportProduct('Kept');
    $gone = reportProduct('Gone');
    reportSale('2026-03-10 08:00:00', [[$kept, 2, '10.00', '6.00']]);
    reportSale('2026-03-10 09:00:00', [[$gone, 5, '10.00', '6.00']], ['voided' => true]);

    $period = reportPeriod(DateRangePreset::Today);

    expect($this->report->summary($period))->toBe(['revenue' => '20.00', 'profit' => '8.00', 'sales_count' => 1, 'items_sold' => 2])
        ->and(array_column($this->report->topProducts($period, 10), 'name'))->toBe(['Kept']);
});

test('an empty period gives zeros and no products', function (): void {
    $period = reportPeriod(DateRangePreset::Today);

    expect($this->report->summary($period))->toBe(['revenue' => '0.00', 'profit' => '0.00', 'sales_count' => 0, 'items_sold' => 0])
        ->and($this->report->topProducts($period, 10))->toBe([]);
});

test('a refund is deducted on the refund date, not the sale date', function (): void {
    $product = reportProduct();
    $sale = reportSale('2026-03-09 10:00:00', [[$product, 5, '10.00', '6.00']]);
    $item = $sale->items()->firstOrFail();
    reportRefund($sale, [$item->id => 2], '2026-03-10 09:00:00');

    expect($this->report->summary(reportPeriod(DateRangePreset::Today)))
        ->toBe(['revenue' => '-20.00', 'profit' => '-8.00', 'sales_count' => 0, 'items_sold' => -2])
        ->and($this->report->summary(reportPeriod(DateRangePreset::Yesterday)))
        ->toBe(['revenue' => '50.00', 'profit' => '20.00', 'sales_count' => 1, 'items_sold' => 5]);
});

test('a same-day partial refund gives net figures and still counts the sale', function (): void {
    $product = reportProduct();
    $sale = reportSale('2026-03-10 08:00:00', [[$product, 5, '10.00', '6.00']]);
    reportRefund($sale, [$sale->items()->firstOrFail()->id => 2], '2026-03-10 09:00:00');

    expect($this->report->summary(reportPeriod(DateRangePreset::Today)))
        ->toBe(['revenue' => '30.00', 'profit' => '12.00', 'sales_count' => 1, 'items_sold' => 3]);
});

test('figures agree for data written by RefundSale', function (): void {
    $product = reportProduct('Widget', '10.00', '6.00');
    $sale = reportSale('2026-03-10 08:00:00', [[$product, 5, '10.00', '6.00']]);
    app(RefundSale::class)->handle($this->owner, $sale, [$sale->items()->firstOrFail()->id => 2], 'Damaged');

    $period = reportPeriod(DateRangePreset::Today);

    expect($this->report->summary($period))->toBe(['revenue' => '30.00', 'profit' => '12.00', 'sales_count' => 1, 'items_sold' => 3])
        ->and($this->report->topProducts($period, 10))
        ->toBe([['product_id' => $product->id, 'name' => 'Widget', 'quantity' => 3, 'revenue' => '30.00', 'profit' => '12.00']]);
});

test('the day boundary follows the shop timezone', function (): void {
    reportTimezone('Europe/Kyiv');
    $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00:00', 'Europe/Kyiv'));
    $product = reportProduct();
    $late = reportSale('2026-03-10 21:30:00', [[$product, 1, '10.00', '6.00']]);
    reportSale('2026-03-09 22:00:00', [[$product, 1, '20.00', '12.00']]);
    reportSale('2026-03-09 21:59:59', [[$product, 1, '40.00', '1.00']]);
    reportSale('2026-03-10 22:00:00', [[$product, 1, '80.00', '1.00']]);
    reportRefund($late, [$late->items()->firstOrFail()->id => 1], '2026-03-10 21:30:00');

    $today = $this->report->summary(reportPeriod(DateRangePreset::Today));
    $tomorrow = $this->report->summary(ShopPeriod::periodForPreset(DateRangePreset::Today, CarbonImmutable::parse('2026-03-11 12:00:00', 'Europe/Kyiv')));

    expect($today)->toBe(['revenue' => '20.00', 'profit' => '8.00', 'sales_count' => 2, 'items_sold' => 1])
        ->and($tomorrow)->toBe(['revenue' => '80.00', 'profit' => '79.00', 'sales_count' => 1, 'items_sold' => 1]);
});

test('a period built in another timezone gives the same result', function (): void {
    $product = reportProduct();
    reportSale('2026-03-10 08:00:00', [[$product, 1, '10.00', '6.00']]);
    reportSale('2026-03-10 23:00:00', [[$product, 1, '20.00', '12.00']]);

    $utc = CarbonPeriod::create(CarbonImmutable::parse('2026-03-10 00:00:00', 'UTC'), CarbonImmutable::parse('2026-03-11 00:00:00', 'UTC'));
    $kyiv = CarbonPeriod::create(CarbonImmutable::parse('2026-03-10 02:00:00', 'Europe/Kyiv'), CarbonImmutable::parse('2026-03-11 02:00:00', 'Europe/Kyiv'));

    expect($this->report->summary($kyiv))->toBe($this->report->summary($utc))
        ->and($this->report->summary($utc)['sales_count'])->toBe(2);
});

test('spring forward day bounds are 23 hours long', function (): void {
    reportTimezone('Europe/Berlin');
    $now = CarbonImmutable::parse('2026-03-29 12:00:00', 'Europe/Berlin');
    $product = reportProduct();
    reportSale('2026-03-28 23:00:00', [[$product, 1, '10.00', '6.00']]);
    reportSale('2026-03-29 22:00:00', [[$product, 1, '20.00', '12.00']]);

    expect($this->report->summary(ShopPeriod::periodForPreset(DateRangePreset::Today, $now))['sales_count'])->toBe(1);
});

test('top products are ordered by net quantity with revenue and profit', function (): void {
    $a = reportProduct('A');
    $b = reportProduct('B');
    reportSale('2026-03-10 08:00:00', [[$a, 5, '10.00', '6.00']]);
    $saleB = reportSale('2026-03-10 09:00:00', [[$b, 8, '20.00', '5.00']]);
    $period = reportPeriod(DateRangePreset::Today);

    expect($this->report->topProducts($period, 10))->toBe([
        ['product_id' => $b->id, 'name' => 'B', 'quantity' => 8, 'revenue' => '160.00', 'profit' => '120.00'],
        ['product_id' => $a->id, 'name' => 'A', 'quantity' => 5, 'revenue' => '50.00', 'profit' => '20.00'],
    ]);

    reportRefund($saleB, [$saleB->items()->firstOrFail()->id => 2], '2026-03-10 10:00:00');

    expect($this->report->topProducts($period, 10)[0])
        ->toBe(['product_id' => $b->id, 'name' => 'B', 'quantity' => 6, 'revenue' => '120.00', 'profit' => '90.00']);
});

test('top products respect the limit', function (): void {
    foreach (range(1, 12) as $number) {
        reportSale('2026-03-10 08:00:00', [[reportProduct('P'.$number), $number, '1.00', '0.50']]);
    }

    $top = $this->report->topProducts(reportPeriod(DateRangePreset::Today), 10);

    expect($top)->toHaveCount(10)
        ->and($top[0]['name'])->toBe('P12');
});

test('equal quantities are ordered by revenue then product id', function (): void {
    $cheap = reportProduct('Cheap');
    $firstTie = reportProduct('FirstTie');
    $secondTie = reportProduct('SecondTie');
    $dear = reportProduct('Dear');
    reportSale('2026-03-10 08:00:00', [
        [$cheap, 2, '1.00', '0.50'],
        [$secondTie, 2, '5.00', '1.00'],
        [$firstTie, 2, '5.00', '1.00'],
        [$dear, 2, '9.00', '1.00'],
    ]);

    $names = array_column($this->report->topProducts(reportPeriod(DateRangePreset::Today), 10), 'name');

    expect($names)->toBe(['Dear', 'FirstTie', 'SecondTie', 'Cheap']);
});

test('archived and renamed products appear once under the current name', function (): void {
    $product = reportProduct('Old name');
    $archived = reportProduct('Archived one');
    reportSale('2026-03-10 08:00:00', [[$product, 1, '10.00', '6.00'], [$archived, 1, '10.00', '6.00']]);
    $product->update(['name' => 'New name']);
    reportSale('2026-03-10 09:00:00', [[$product, 2, '10.00', '6.00']]);
    $archived->delete();

    $top = $this->report->topProducts(reportPeriod(DateRangePreset::Today), 10);

    expect(array_column($top, 'name'))->toBe(['New name', 'Archived one'])
        ->and($top[0]['quantity'])->toBe(3);
});

test('products with net quantity of zero or less are omitted', function (): void {
    $full = reportProduct('Full');
    $old = reportProduct('Old');
    $kept = reportProduct('Kept');
    $fullSale = reportSale('2026-03-10 08:00:00', [[$full, 2, '10.00', '6.00'], [$kept, 1, '10.00', '6.00']]);
    $oldSale = reportSale('2026-03-09 08:00:00', [[$old, 3, '10.00', '6.00']]);
    reportRefund($fullSale, [$fullSale->items()->where('product_id', $full->id)->firstOrFail()->id => 2], '2026-03-10 09:00:00');
    reportRefund($oldSale, [$oldSale->items()->firstOrFail()->id => 1], '2026-03-10 09:00:00');

    expect(array_column($this->report->topProducts(reportPeriod(DateRangePreset::Today), 10), 'name'))->toBe(['Kept']);
});

test('summary matches the sales history rule when refunds stay inside the period', function (): void {
    $product = reportProduct();
    $sale = reportSale('2026-03-10 08:00:00', [[$product, 4, '10.00', '6.00']]);
    reportRefund($sale, [$sale->items()->firstOrFail()->id => 1], '2026-03-10 09:00:00');
    reportSale('2026-03-10 10:00:00', [[$product, 1, '10.00', '6.00']]);

    $history = Sale::query()->get()->sum(fn (Sale $sale): int => Money::toCents($sale->total_amount) - Money::toCents($sale->refunded_amount));

    expect(Money::toCents($this->report->summary(reportPeriod(DateRangePreset::Today))['revenue']))->toBe($history);
});

test('invalid arguments are rejected', function (): void {
    $open = CarbonPeriod::create(CarbonImmutable::parse('2026-03-10', 'UTC'));
    $open->setEndDate(null);

    expect(fn () => $this->report->summary($open))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->report->topProducts(reportPeriod(DateRangePreset::Today), 0))->toThrow(InvalidArgumentException::class);
});

test('a bound with microseconds is rejected', function (): void {
    $period = CarbonPeriod::create(CarbonImmutable::parse('2026-03-10 00:00:00', 'UTC'), CarbonImmutable::parse('2026-03-10', 'UTC')->endOfDay());

    expect(fn () => $this->report->summary($period))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->report->topProducts($period, 5))->toThrow(InvalidArgumentException::class);
});

test('aggregate normalisation maps null to zero and rejects non-numeric values', function (): void {
    $integer = new ReflectionMethod(SalesReport::class, 'integer');

    expect($integer->invoke($this->report, null))->toBe(0)
        ->and($integer->invoke($this->report, '12.50'))->toBe(13)
        ->and(fn () => $integer->invoke($this->report, 'abc'))->toThrow(UnexpectedValueException::class);
});
