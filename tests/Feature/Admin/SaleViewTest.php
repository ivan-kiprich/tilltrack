<?php

declare(strict_types=1);

use App\Enums\SaleStatus;
use App\Filament\Resources\Sales\Pages\ViewSale;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleRefund;
use App\Models\SaleRefundItem;
use App\Models\User;
use App\Settings\ShopSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->owner = User::factory()->owner()->create();
    $this->actingAs($this->owner);
});

function viewSale(Sale $sale): mixed
{
    return Livewire::test(ViewSale::class, ['record' => $sale->getRouteKey()]);
}

function saleLine(Sale $sale, array $attributes = []): SaleItem
{
    return SaleItem::factory()->create(array_merge(['sale_id' => $sale->id], $attributes));
}

test('the header shows number, shop-timezone sold-at, recorder and status', function (): void {
    $settings = app(ShopSettings::class);
    $settings->timezone = 'Asia/Tokyo';
    $settings->save();
    app()->forgetInstance(ShopSettings::class);

    $recorder = User::factory()->staff()->inactive()->create(['name' => 'Gone Staff']);
    $sale = Sale::factory()->soldAt(CarbonImmutable::parse('2026-03-01 14:30:00', 'UTC'))->create(['user_id' => $recorder->id]);

    viewSale($sale)
        ->assertSuccessful()
        ->assertSeeText($sale->number)
        ->assertSeeText('Gone Staff')
        ->assertSeeText('Completed')
        ->assertSeeText('23:30');
});

test('lines show snapshotted prices and gross line profit, not the current product', function (): void {
    $product = Product::factory()->create(['name' => 'Widget']);
    $sale = Sale::factory()->create(['total_amount' => '24.97', 'total_cost' => '13.17']);
    saleLine($sale, ['product_id' => $product->id, 'product_name' => 'Widget', 'quantity' => 3, 'unit_price' => '4.99', 'unit_cost' => '2.10', 'line_total' => '14.97', 'line_cost' => '6.30']);
    saleLine($sale, ['product_id' => $product->id, 'product_name' => 'Widget', 'quantity' => 1, 'unit_price' => '10.00', 'unit_cost' => '7.50', 'line_total' => '10.00', 'line_cost' => '7.50']);
    $product->update(['name' => 'Renamed', 'selling_price' => '99.00']);

    viewSale($sale)
        ->assertSeeText('Widget')
        ->assertDontSeeText('Renamed')
        ->assertSeeText('4.99')
        ->assertSeeText('14.97')
        ->assertSeeText('8.67')
        ->assertSeeText('2.50')
        ->assertSeeText('24.97')
        ->assertSeeText('11.80');
});

test('an archived product line keeps its snapshot name with a marker', function (): void {
    $product = Product::factory()->create();
    $sale = Sale::factory()->create();
    saleLine($sale, ['product_id' => $product->id, 'product_name' => 'Old Gadget']);
    $product->delete();

    viewSale($sale)->assertSuccessful()->assertSeeText('Old Gadget (archived)');
});

test('voided sales show who, when and why, with a placeholder for a missing voider', function (): void {
    $voider = User::factory()->create(['name' => 'Anna']);
    $sale = Sale::factory()->voided()->create(['voided_by' => $voider->id, 'void_reason' => 'Entered twice']);

    viewSale($sale)
        ->assertSeeText('Entered twice')
        ->assertSeeText('Anna')
        ->assertSeeText('Voided sales are excluded');

    $orphan = Sale::factory()->voided()->create(['void_reason' => 'Oops']);
    $orphan->forceFill(['voided_by' => null])->saveQuietly();

    viewSale($orphan)->assertSeeText('Unknown user');

    viewSale(Sale::factory()->create())->assertDontSeeText('Voided sales are excluded');
});

test('refunds are listed oldest first with items, per-line refunded quantity and net profit', function (): void {
    $sale = Sale::factory()->create(['total_amount' => '30.00', 'total_cost' => '20.00']);
    $item = saleLine($sale, ['quantity' => 3, 'refunded_quantity' => 2, 'unit_price' => '10.00', 'unit_cost' => '6.00', 'line_total' => '30.00', 'line_cost' => '18.00']);
    $later = SaleRefund::factory()->create(['sale_id' => $sale->id, 'amount' => '10.00', 'cost_amount' => '6.00', 'reason' => 'Second one', 'refunded_at' => '2026-03-03 10:00:00']);
    $earlier = SaleRefund::factory()->create(['sale_id' => $sale->id, 'amount' => '10.00', 'cost_amount' => '6.00', 'reason' => 'First one', 'refunded_at' => '2026-03-02 10:00:00']);
    SaleRefundItem::factory()->create(['sale_refund_id' => $later->id, 'sale_item_id' => $item->id, 'quantity' => 1, 'returned_to_stock' => false]);
    SaleRefundItem::factory()->create(['sale_refund_id' => $earlier->id, 'sale_item_id' => $item->id, 'quantity' => 1]);

    $profit = $sale->fresh()->load('refunds')->profit;

    viewSale($sale)
        ->assertSeeTextInOrder(['First one', 'Second one'])
        ->assertSeeText('Refunded cost')
        ->assertSeeText('20.00')
        ->assertSeeText($profit);

    viewSale(Sale::factory()->create())->assertDontSeeText('Refunded cost');
});

test('reasons are escaped', function (): void {
    $sale = Sale::factory()->voided()->create(['void_reason' => '<b>x</b>']);

    viewSale($sale)->assertSee('&lt;b&gt;x&lt;/b&gt;', false)->assertDontSee('<b>x</b>', false);
});

test('access is limited to active owners and unknown ids are 404', function (): void {
    $sale = Sale::factory()->create();
    $url = '/admin/sales/'.$sale->getRouteKey();

    $this->get($url)->assertOk();

    auth()->logout();
    $this->get($url)->assertRedirect();

    $this->actingAs(User::factory()->staff()->create(['id' => 900]));
    $this->get('/admin/sales/'.Sale::factory()->create(['user_id' => 900])->getRouteKey())->assertForbidden();

    $this->actingAs(User::factory()->create());
    $this->get($url)->assertForbidden();

    $this->actingAs(User::factory()->owner()->inactive()->create());
    $this->get($url)->assertRedirect();

    $this->actingAs($this->owner);
    $this->get('/admin/sales/999999')->assertNotFound();
    $this->get('/admin/sales/abc')->assertNotFound();
});

test('the header actions are void and refund, shown according to the sale status', function (): void {
    $completed = viewSale(Sale::factory()->create());

    expect(collect($completed->instance()->getCachedHeaderActions())->map->getName()->all())->toBe(['void', 'refund']);
    $completed->assertActionVisible('void');

    $partial = Sale::factory()->create(['status' => SaleStatus::PartiallyRefunded]);
    saleLine($partial, ['quantity' => 2, 'refunded_quantity' => 1]);
    viewSale($partial)->assertActionHidden('void')->assertActionVisible('refund');

    foreach ([SaleStatus::Refunded, SaleStatus::Voided] as $status) {
        viewSale(Sale::factory()->create(['status' => $status]))->assertActionHidden('void')->assertActionHidden('refund');
    }
});

test('the query count does not grow with lines and refunds', function (): void {
    $build = function (int $lines, int $refunds): Sale {
        $sale = Sale::factory()->create();
        $items = collect(range(1, $lines))->map(fn (): SaleItem => saleLine($sale));
        foreach (range(1, $refunds) as $i) {
            SaleRefundItem::factory()->create(['sale_refund_id' => SaleRefund::factory()->create(['sale_id' => $sale->id])->id, 'sale_item_id' => $items->first()->id]);
        }

        return $sale;
    };
    $count = function (Sale $sale): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        viewSale($sale);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    $count($build(1, 1));

    $small = $count($build(2, 1));
    $large = $count($build(10, 4));

    expect($large)->toBe($small);
});

test('a view permission revoked after mount refuses the next round-trip', function (): void {
    $page = viewSale(Sale::factory()->create());

    Gate::before(fn (User $user, string $ability): ?bool => $ability === 'view' ? false : null);

    $page->call('$refresh')->assertForbidden();
});
