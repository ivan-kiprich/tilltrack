<?php

declare(strict_types=1);

use App\Enums\DateRangePreset;
use App\Enums\SaleStatus;
use App\Filament\Resources\Sales\Pages\ListSales;
use App\Filament\Resources\Sales\SaleResource;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleRefund;
use App\Models\User;
use App\Settings\ShopSettings;
use App\Support\ShopPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->owner = User::factory()->owner()->create();
    $this->actingAs($this->owner);
});

function historyTimezone(string $timezone): void
{
    $settings = app(ShopSettings::class);
    $settings->timezone = $timezone;
    $settings->save();
    app()->forgetInstance(ShopSettings::class);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function historySale(string $soldAt, array $attributes = [], ?User $user = null): Sale
{
    return Sale::factory()->soldAt(CarbonImmutable::parse($soldAt, 'UTC'))->create(array_merge([
        'user_id' => ($user ?? test()->owner)->id,
    ], $attributes));
}

/**
 * @param  array<string, mixed>  $attributes
 */
function historyRefund(Sale $sale, string $amount, string $cost, array $attributes = []): SaleRefund
{
    return SaleRefund::factory()->create(array_merge([
        'sale_id' => $sale->id,
        'amount' => $amount,
        'cost_amount' => $cost,
    ], $attributes));
}

function historySummary(mixed $livewire, string $column, string $id): mixed
{
    return $livewire->instance()->getTable()->getColumn($column)->getSummarizer($id)
        ->query($livewire->instance()->getAllTableSummaryQuery())
        ->selectedState([])
        ->getState();
}

test('the list shows newest first with an id tie-break', function (): void {
    $older = historySale('2026-03-01 10:00:00');
    $newerSmallId = historySale('2026-03-03 10:00:00');
    $olderOnly = historySale('2026-03-01 10:00:00');
    $newerSmallId->forceFill(['sold_at' => '2026-03-05 10:00:00'])->save();

    Livewire::test(ListSales::class)
        ->assertCanSeeTableRecords([$newerSmallId, $olderOnly, $older], inOrder: true);
});

test('rows show the number, items, total, profit, recorder and status', function (): void {
    $sale = historySale('2026-03-01 10:00:00', ['total_amount' => '30.00', 'total_cost' => '20.00']);
    $product = Product::factory()->create();
    foreach ([2, 3] as $quantity) {
        SaleItem::factory()->create(['sale_id' => $sale->id, 'product_id' => $product->id, 'quantity' => $quantity]);
    }
    historyRefund($sale, '10.00', '6.00');

    Livewire::test(ListSales::class)
        ->assertTableColumnStateSet('number', $sale->fresh()->number, $sale)
        ->assertTableColumnStateSet('items_sum_quantity', 5, $sale)
        ->assertTableColumnStateSet('profit', '6.00', $sale)
        ->assertTableColumnStateSet('recordedBy.name', $this->owner->name, $sale)
        ->assertTableColumnStateSet('status', SaleStatus::Completed, $sale);
});

test('today uses the shop timezone in zones east and west of UTC', function (string $timezone, string $before, string $start, string $inside, string $end): void {
    historyTimezone($timezone);
    $this->travelTo(CarbonImmutable::parse($inside, 'UTC'));

    $outsideBefore = historySale($before);
    $atStart = historySale($start);
    $middle = historySale($inside);
    $atEnd = historySale($end);

    Livewire::test(ListSales::class)
        ->filterTable('sold_at', ['preset' => 'today'])
        ->assertCanSeeTableRecords([$atStart, $middle])
        ->assertCanNotSeeTableRecords([$outsideBefore, $atEnd]);
})->with([
    'Tokyo' => ['Asia/Tokyo', '2026-03-09 14:59:59', '2026-03-09 15:00:00', '2026-03-10 05:00:00', '2026-03-10 15:00:00'],
    'Los Angeles' => ['America/Los_Angeles', '2026-03-10 06:59:59', '2026-03-10 07:00:00', '2026-03-10 20:00:00', '2026-03-11 07:00:00'],
]);

test('the other presets and custom ranges cover the right days', function (string $now, array $filter, array $included, array $excluded): void {
    historyTimezone('UTC');
    $this->travelTo(CarbonImmutable::parse($now, 'UTC'));
    $sales = collect(array_merge($included, $excluded))->mapWithKeys(fn (string $at): array => [$at => historySale($at)]);

    Livewire::test(ListSales::class)
        ->filterTable('sold_at', $filter)
        ->assertCanSeeTableRecords($sales->only($included)->values())
        ->assertCanNotSeeTableRecords($sales->only($excluded)->values());
})->with([
    'yesterday' => ['2026-03-11 12:00:00', ['preset' => 'yesterday'], ['2026-03-10 00:00:00', '2026-03-10 23:59:59'], ['2026-03-09 23:59:59', '2026-03-11 00:00:00']],
    'this week on a Sunday' => ['2026-03-15 12:00:00', ['preset' => 'this_week'], ['2026-03-09 00:00:00', '2026-03-15 10:00:00'], ['2026-03-08 23:59:59']],
    'this week on a Monday' => ['2026-03-16 12:00:00', ['preset' => 'this_week'], ['2026-03-16 00:00:00'], ['2026-03-15 23:59:59']],
    'last 7 days' => ['2026-03-20 12:00:00', ['preset' => 'last_7_days'], ['2026-03-14 00:00:00', '2026-03-20 10:00:00'], ['2026-03-13 23:59:59']],
    'this month' => ['2026-03-20 12:00:00', ['preset' => 'this_month'], ['2026-03-01 00:00:00', '2026-03-20 08:00:00'], ['2026-02-28 23:59:59']],
    'custom inclusive' => ['2026-03-20 12:00:00', ['preset' => 'custom', 'from' => '2026-03-05', 'until' => '2026-03-06'], ['2026-03-05 00:00:00', '2026-03-06 23:59:59'], ['2026-03-04 23:59:59', '2026-03-07 00:00:00']],
    'custom reversed' => ['2026-03-20 12:00:00', ['preset' => 'custom', 'from' => '2026-03-06', 'until' => '2026-03-05'], ['2026-03-05 12:00:00'], ['2026-03-07 00:00:00']],
    'custom single bound' => ['2026-03-20 12:00:00', ['preset' => 'custom', 'from' => '2026-03-10', 'until' => null], ['2026-03-10 00:00:00', '2026-04-01 00:00:00'], ['2026-03-09 23:59:59']],
]);

test('daylight saving days are 23 and 25 hours long', function (string $day, string $dayStartUtc, string $nextStartUtc): void {
    historyTimezone('Europe/Berlin');
    [$start, $end] = ShopPeriod::forPreset(DateRangePreset::Today, CarbonImmutable::parse($day.' 12:00:00', 'Europe/Berlin'));

    expect($start->format('Y-m-d H:i:s'))->toBe($dayStartUtc)
        ->and($end->format('Y-m-d H:i:s'))->toBe($nextStartUtc);

    $this->travelTo(CarbonImmutable::parse($day.' 12:00:00', 'Europe/Berlin'));
    $inside = historySale($dayStartUtc);
    $outside = historySale($nextStartUtc);

    Livewire::test(ListSales::class)
        ->filterTable('sold_at', ['preset' => 'today'])
        ->assertCanSeeTableRecords([$inside])
        ->assertCanNotSeeTableRecords([$outside]);
})->with([
    'spring forward (23 h)' => ['2026-03-29', '2026-03-28 23:00:00', '2026-03-29 22:00:00'],
    'fall back (25 h)' => ['2026-10-25', '2026-10-24 22:00:00', '2026-10-25 23:00:00'],
]);

test('a persisted today moves with the clock', function (): void {
    historyTimezone('UTC');
    $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00:00', 'UTC'));
    $first = historySale('2026-03-10 09:00:00');
    $second = historySale('2026-03-11 09:00:00');

    Livewire::test(ListSales::class)
        ->filterTable('sold_at', ['preset' => 'today'])
        ->assertCanSeeTableRecords([$first])
        ->assertCanNotSeeTableRecords([$second]);

    $this->travelTo(CarbonImmutable::parse('2026-03-11 12:00:00', 'UTC'));

    Livewire::test(ListSales::class)
        ->assertCanSeeTableRecords([$second])
        ->assertCanNotSeeTableRecords([$first]);
});

test('tampered filter input is ignored without errors', function (): void {
    $sale = historySale('2026-03-10 09:00:00');

    foreach ([
        ['preset' => 'bogus'],
        ['preset' => 'custom', 'from' => 'not-a-date', 'until' => '2026-02-30'],
        ['preset' => 'custom', 'from' => '', 'until' => '2026-13-45'],
    ] as $data) {
        Livewire::test(ListSales::class)
            ->filterTable('sold_at', $data)
            ->assertSuccessful()
            ->assertCanSeeTableRecords([$sale]);
    }

    Livewire::test(ListSales::class)
        ->filterTable('status', ['bogus'])
        ->assertSuccessful()
        ->filterTable('user_id', 999999)
        ->assertSuccessful()
        ->assertCanNotSeeTableRecords([$sale]);
});

test('status and user filters work and combine', function (): void {
    $staff = User::factory()->staff()->inactive()->create(['name' => 'Gone Staff']);
    $completed = historySale('2026-03-10 09:00:00');
    $voided = historySale('2026-03-10 10:00:00', ['status' => SaleStatus::Voided]);
    $refunded = historySale('2026-03-10 11:00:00', ['status' => SaleStatus::PartiallyRefunded], $staff);
    $staffCompleted = historySale('2026-03-10 12:00:00', [], $staff);

    Livewire::test(ListSales::class)
        ->filterTable('status', [SaleStatus::Voided->value])
        ->assertCanSeeTableRecords([$voided])
        ->assertCanNotSeeTableRecords([$completed, $refunded, $staffCompleted])
        ->removeTableFilter('status')
        ->filterTable('status', [SaleStatus::Completed->value, SaleStatus::PartiallyRefunded->value])
        ->assertCanSeeTableRecords([$completed, $refunded, $staffCompleted])
        ->assertCanNotSeeTableRecords([$voided])
        ->filterTable('user_id', $staff->id)
        ->assertCanSeeTableRecords([$refunded, $staffCompleted])
        ->assertCanNotSeeTableRecords([$completed, $voided]);

    $options = Livewire::test(ListSales::class)->instance()->getTable()->getFilter('user_id')->getOptions();
    expect($options[$staff->id])->toBe('Gone Staff (Staff, inactive)')
        ->and($options[$this->owner->id])->toEndWith('(Owner)');
});

test('the summary deducts refunds exactly and ignores voided sales', function (): void {
    $a = historySale('2026-03-10 09:00:00', ['total_amount' => '10.10', 'total_cost' => '4.05']);
    $b = historySale('2026-03-10 10:00:00', ['total_amount' => '20.20', 'total_cost' => '10.10', 'status' => SaleStatus::PartiallyRefunded]);
    $c = historySale('2026-03-10 11:00:00', ['total_amount' => '5.00', 'total_cost' => '2.00']);
    historySale('2026-03-10 12:00:00', ['total_amount' => '99.00', 'total_cost' => '1.00', 'status' => SaleStatus::Voided]);
    historyRefund($b, '4.70', '2.30');
    historyRefund($b, '0.10', '0.05');

    $livewire = Livewire::test(ListSales::class);

    expect(historySummary($livewire, 'total_amount', 'revenue'))->toBe('30.50')
        ->and(historySummary($livewire, 'profit', 'profit'))->toBe('16.70')
        ->and(historySummary($livewire, 'number', 'count'))->toBe(3)
        ->and($a->id)->not->toBe($c->id);
});

test('the summary covers all pages, filters and refunds dated outside the period', function (): void {
    foreach (range(1, 30) as $i) {
        historySale('2026-03-10 09:00:00', ['total_amount' => '1.00', 'total_cost' => '0.50']);
    }
    $old = historySale('2026-02-01 09:00:00', ['total_amount' => '8.00', 'total_cost' => '3.00']);
    historyRefund($old, '2.00', '1.00', ['refunded_at' => '2026-03-10 09:00:00']);
    historySale('2026-03-10 09:00:00', ['status' => SaleStatus::Voided, 'total_amount' => '50.00']);

    $livewire = Livewire::test(ListSales::class)
        ->filterTable('sold_at', ['preset' => 'custom', 'from' => '2026-03-01', 'until' => '2026-03-31']);
    expect(historySummary($livewire, 'number', 'count'))->toBe(30)
        ->and(historySummary($livewire, 'total_amount', 'revenue'))->toBe('30.00');

    $livewire->removeTableFilters();
    expect(historySummary($livewire, 'number', 'count'))->toBe(31)
        ->and(historySummary($livewire, 'total_amount', 'revenue'))->toBe('36.00')
        ->and(historySummary($livewire, 'profit', 'profit'))->toBe('19.00');

    $livewire->filterTable('status', [SaleStatus::Voided->value]);
    expect(historySummary($livewire, 'number', 'count'))->toBe(0)
        ->and(historySummary($livewire, 'total_amount', 'revenue'))->toBe('0.00')
        ->and(historySummary($livewire, 'profit', 'profit'))->toBe('0.00');

    $livewire->filterTable('status', [SaleStatus::Refunded->value]);
    expect(historySummary($livewire, 'number', 'count'))->toBe(0)
        ->and(historySummary($livewire, 'total_amount', 'revenue'))->toBe('0.00');
});

test('only owners can open the list', function (): void {
    auth()->logout();
    $this->get('/admin/sales')->assertRedirect(route('login'));

    $this->actingAs(User::factory()->staff()->create());
    Livewire::test(ListSales::class)->assertForbidden();
    $this->get('/admin/sales')->assertForbidden();

    $this->actingAs(User::factory()->create());
    $this->get('/admin/sales')->assertForbidden();

});

test('an inactive owner is signed out', function (): void {
    $this->actingAs(User::factory()->owner()->inactive()->create());

    $this->get('/admin/sales')->assertRedirect(route('login'));
});

test('the resource is read-only', function (): void {
    expect(SaleResource::canCreate())->toBeFalse()
        ->and(Route::has('filament.admin.resources.sales.create'))->toBeFalse()
        ->and(Route::has('filament.admin.resources.sales.edit'))->toBeFalse()
        ->and(Route::has('filament.admin.resources.sales.view'))->toBeTrue();

    $sale = historySale('2026-03-01 10:00:00');
    $table = Livewire::test(ListSales::class)->instance()->getTable();

    expect($table->getRecordUrl($sale))->toBe(SaleResource::getUrl('view', ['record' => $sale]))
        ->and($table->getRecordActions())->toBeEmpty()
        ->and($table->getFlatBulkActions())->toBeEmpty()
        ->and(Livewire::test(ListSales::class)->instance()->getCachedHeaderActions())->toBeEmpty();
});

test('a sale of an archived product is still listed with the same figures', function (): void {
    $sale = historySale('2026-03-10 09:00:00', ['total_amount' => '12.00', 'total_cost' => '5.00']);
    $product = Product::factory()->create();
    SaleItem::factory()->create(['sale_id' => $sale->id, 'product_id' => $product->id, 'quantity' => 4]);
    $product->delete();

    Livewire::test(ListSales::class)
        ->assertCanSeeTableRecords([$sale])
        ->assertTableColumnStateSet('items_sum_quantity', 4, $sale)
        ->assertTableColumnStateSet('profit', '7.00', $sale);
});

test('rendering runs a constant number of queries', function (): void {
    $countQueries = function (): int {
        DB::enableQueryLog();
        Livewire::test(ListSales::class);
        $count = count(array_filter(DB::getQueryLog(), fn (array $query): bool => ! str_contains($query['query'], '"permissions"')));
        DB::disableQueryLog();
        DB::flushQueryLog();

        return $count;
    };

    foreach (range(1, 3) as $i) {
        $sale = historySale('2026-03-10 09:00:00', ['total_amount' => '5.00']);
        historyRefund($sale, '1.00', '0.50');
    }
    $countQueries();
    $few = $countQueries();

    foreach (range(1, 7) as $i) {
        $sale = historySale('2026-03-10 09:00:00', ['total_amount' => '5.00'], User::factory()->staff()->create());
        historyRefund($sale, '1.00', '0.50');
    }

    expect($countQueries())->toBe($few);
});

test('the navigation lists sales history after new sale at /admin/sales', function (): void {
    expect(SaleResource::getUrl())->toEndWith('/admin/sales')
        ->and(SaleResource::getNavigationSort())->toBe(0);

    $this->get('/admin')->assertSeeInOrder(['New Sale', 'Sales history']);
});

test('the recorded by filter labels a user without a role', function (): void {
    $roleless = User::factory()->create(['name' => 'Roleless Rita']);
    historySale('2026-03-10 09:00:00', [], $roleless);

    $options = Livewire::test(ListSales::class)->instance()->getTable()->getFilter('user_id')->getOptions();

    expect($options[$roleless->id])->toBe('Roleless Rita (No role)');
});

test('a custom preset has no fixed bounds', function (): void {
    ShopPeriod::forPreset(DateRangePreset::Custom);
})->throws(InvalidArgumentException::class);
