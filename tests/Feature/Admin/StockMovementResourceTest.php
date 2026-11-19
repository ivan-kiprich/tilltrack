<?php

declare(strict_types=1);

use App\Enums\StockAdjustmentMode;
use App\Enums\StockAdjustmentReason;
use App\Enums\StockMovementType;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\RelationManagers\StockMovementsRelationManager;
use App\Filament\Resources\Sales\SaleResource;
use App\Filament\Resources\StockMovements\Pages\ListStockMovements;
use App\Filament\Resources\StockMovements\StockMovementResource;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleRefund;
use App\Models\StockMovement;
use App\Models\StockReceipt;
use App\Models\User;
use App\Settings\ShopSettings;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->owner = User::factory()->owner()->create();
    $this->actingAs($this->owner);
    $this->product = Product::factory()->create(['quantity' => 10]);
});

function movement(Product $product, array $attributes = []): StockMovement
{
    return StockMovement::factory()->adjustment()->create(array_merge(['product_id' => $product->id], $attributes));
}

test('the list shows newest first with an id tie-break', function (): void {
    $same = now()->subDay();
    $first = movement($this->product, ['created_at' => $same]);
    $second = movement($this->product, ['created_at' => $same]);
    $newest = movement($this->product, ['created_at' => now()]);

    Livewire::test(ListStockMovements::class)
        ->assertCanSeeTableRecords([$newest, $second, $first], inOrder: true);
});

test('it filters by product including archived ones', function (): void {
    $archived = Product::factory()->create();
    $mine = movement($this->product);
    $theirs = movement($archived);
    $archived->delete();

    Livewire::test(ListStockMovements::class)
        ->assertCanSeeTableRecords([$mine, $theirs])
        ->assertSee('(archived)')
        ->filterTable('product_id', $archived->id)
        ->assertCanSeeTableRecords([$theirs])
        ->assertCanNotSeeTableRecords([$mine]);
});

test('it filters by several types', function (): void {
    $adjustment = movement($this->product);
    $import = StockMovement::factory()->import()->create(['product_id' => $this->product->id]);
    $initial = StockMovement::factory()->initial()->create(['product_id' => $this->product->id]);

    Livewire::test(ListStockMovements::class)
        ->filterTable('type', [StockMovementType::Adjustment->value, StockMovementType::Import->value])
        ->assertCanSeeTableRecords([$adjustment, $import])
        ->assertCanNotSeeTableRecords([$initial]);
});

test('the date range is inclusive on both ends in the shop timezone', function (): void {
    $settings = app(ShopSettings::class);
    $settings->timezone = 'Asia/Tokyo';
    $settings->save();

    // Tokyo 2026-03-10 00:00 and 23:59 are 2026-03-09 15:00 / 14:59 UTC next day boundaries.
    $startEdge = movement($this->product, ['created_at' => '2026-03-09 15:00:00']);
    $endEdge = movement($this->product, ['created_at' => '2026-03-10 14:59:59']);
    $before = movement($this->product, ['created_at' => '2026-03-09 14:59:59']);
    $after = movement($this->product, ['created_at' => '2026-03-10 15:00:00']);

    Livewire::test(ListStockMovements::class)
        ->filterTable('created_at', ['from' => '2026-03-10', 'until' => '2026-03-10'])
        ->assertCanSeeTableRecords([$startEdge, $endEdge])
        ->assertCanNotSeeTableRecords([$before, $after]);
});

test('single bounds work and a reversed range is swapped', function (): void {
    $old = movement($this->product, ['created_at' => '2026-01-01 12:00:00']);
    $new = movement($this->product, ['created_at' => '2026-02-01 12:00:00']);

    Livewire::test(ListStockMovements::class)
        ->filterTable('created_at', ['from' => '2026-01-15', 'until' => null])
        ->assertCanSeeTableRecords([$new])
        ->assertCanNotSeeTableRecords([$old])
        ->filterTable('created_at', ['from' => null, 'until' => '2026-01-15'])
        ->assertCanSeeTableRecords([$old])
        ->assertCanNotSeeTableRecords([$new])
        ->filterTable('created_at', ['from' => '2026-03-01', 'until' => '2025-12-01'])
        ->assertCanSeeTableRecords([$old, $new]);
});

test('the resource is read-only', function (): void {
    expect(Route::has('filament.admin.resources.stock-movements.create'))->toBeFalse()
        ->and(Route::has('filament.admin.resources.stock-movements.edit'))->toBeFalse()
        ->and(Route::has('filament.admin.resources.stock-movements.view'))->toBeFalse();

    Livewire::test(ListStockMovements::class)
        ->assertActionDoesNotExist('create')
        ->assertActionDoesNotExist(TestAction::make('edit')->table($this->product->stockMovements()->first() ?? movement($this->product)))
        ->assertActionDoesNotExist(TestAction::make('delete')->table()->bulk());

    Livewire::test(StockMovementsRelationManager::class, ['ownerRecord' => $this->product, 'pageClass' => EditProduct::class])
        ->assertActionDoesNotExist(TestAction::make('edit')->table($this->product->stockMovements()->first() ?? movement($this->product)))
        ->assertActionDoesNotExist(TestAction::make('delete')->table()->bulk());
});

test('the relation manager shows only that products rows', function (): void {
    $mine = movement($this->product);
    $other = movement(Product::factory()->create());

    Livewire::test(StockMovementsRelationManager::class, ['ownerRecord' => $this->product, 'pageClass' => EditProduct::class])
        ->assertCanSeeTableRecords([$mine])
        ->assertCanNotSeeTableRecords([$other])
        ->assertTableColumnHidden('product.name');
});

test('an adjustment row shows change, before, after, user, reason and note', function (): void {
    $row = movement($this->product, [
        'quantity_change' => -3,
        'quantity_after' => 7,
        'reason' => StockAdjustmentReason::Damaged,
        'note' => 'dropped on floor',
        'user_id' => $this->owner->id,
    ]);

    Livewire::test(ListStockMovements::class)
        ->assertTableColumnStateSet('quantity_change', -3, $row)
        ->assertTableColumnStateSet('quantity_before', 10, $row)
        ->assertTableColumnStateSet('quantity_after', 7, $row)
        ->assertTableColumnStateSet('user.name', $this->owner->name, $row)
        ->assertTableColumnStateSet('reason', StockAdjustmentReason::Damaged, $row)
        ->assertTableColumnStateSet('note', 'dropped on floor', $row)
        ->assertSeeText('-3');
});

test('a missing user shows the System placeholder', function (): void {
    movement($this->product, ['user_id' => null]);

    Livewire::test(ListStockMovements::class)->assertSeeText('System');
});

test('reference labels cover sale, void, refund, receipt and deleted records', function (): void {
    $sale = Sale::factory()->create();
    $refund = SaleRefund::factory()->create();
    $receipt = StockReceipt::factory()->create();

    $saleRow = movement($this->product, ['type' => StockMovementType::Sale, 'reason' => null, 'reference_type' => 'sale', 'reference_id' => $sale->id]);
    $voidRow = movement($this->product, ['type' => StockMovementType::Void, 'reason' => null, 'reference_type' => 'sale', 'reference_id' => $sale->id]);
    $refundRow = movement($this->product, ['type' => StockMovementType::Refund, 'reason' => null, 'reference_type' => 'sale_refund', 'reference_id' => $refund->id]);
    $receiptRow = StockMovement::factory()->stockIn($receipt)->create(['product_id' => $this->product->id]);
    $goneRow = movement($this->product, ['type' => StockMovementType::Sale, 'reason' => null, 'reference_type' => 'sale', 'reference_id' => 999999]);

    Livewire::test(ListStockMovements::class)
        ->assertTableColumnStateSet('reference', 'Sale #'.$sale->id, $saleRow)
        ->assertTableColumnStateSet('reference', 'Sale #'.$sale->id, $voidRow)
        ->assertTableColumnStateSet('reference', 'Refund on sale #'.$refund->sale_id, $refundRow)
        ->assertTableColumnStateSet('reference', 'Receipt #'.$receipt->id, $receiptRow)
        ->assertTableColumnStateSet('reference', '(deleted)', $goneRow);
});

test('sale and refund references link to the sale view, receipts and deleted rows do not', function (): void {
    $sale = Sale::factory()->create();
    $refund = SaleRefund::factory()->create();
    $receipt = StockReceipt::factory()->create();

    $saleRow = movement($this->product, ['type' => StockMovementType::Sale, 'reason' => null, 'reference_type' => 'sale', 'reference_id' => $sale->id]);
    $voidRow = movement($this->product, ['type' => StockMovementType::Void, 'reason' => null, 'reference_type' => 'sale', 'reference_id' => $sale->id]);
    $refundRow = movement($this->product, ['type' => StockMovementType::Refund, 'reason' => null, 'reference_type' => 'sale_refund', 'reference_id' => $refund->id]);
    $receiptRow = StockMovement::factory()->stockIn($receipt)->create(['product_id' => $this->product->id]);
    $goneRow = movement($this->product, ['type' => StockMovementType::Sale, 'reason' => null, 'reference_type' => 'sale', 'reference_id' => 999999]);

    $table = Livewire::test(ListStockMovements::class)->instance()->getTable();
    $url = fn (StockMovement $row): ?string => $table->getColumn('reference')->record($row->load('reference'))->getUrl();

    expect($url($saleRow))->toBe(SaleResource::getUrl('view', ['record' => $sale]))
        ->and($url($voidRow))->toBe(SaleResource::getUrl('view', ['record' => $sale]))
        ->and($url($refundRow))->toBe(SaleResource::getUrl('view', ['record' => $refund->sale_id]))
        ->and($url($receiptRow))->toBeNull()
        ->and($url($goneRow))->toBeNull();

    Livewire::test(StockMovementsRelationManager::class, ['ownerRecord' => $this->product, 'pageClass' => EditProduct::class])
        ->assertSeeHtml(SaleResource::getUrl('view', ['record' => $sale]));
});

test('stock-in rows fall back to the receipt note', function (): void {
    $receipt = StockReceipt::factory()->create(['note' => 'delivery from supplier']);
    $withFallback = StockMovement::factory()->stockIn($receipt)->create(['product_id' => $this->product->id, 'note' => null]);
    $ownNote = StockMovement::factory()->stockIn($receipt)->create(['product_id' => $this->product->id, 'note' => 'own note']);

    Livewire::test(ListStockMovements::class)
        ->assertTableColumnStateSet('note', 'delivery from supplier', $withFallback)
        ->assertTableColumnStateSet('note', 'own note', $ownNote);
});

test('staff cannot open the list or the relation manager', function (): void {
    $this->actingAs(User::factory()->staff()->create());

    Livewire::test(ListStockMovements::class)->assertForbidden();

    expect(StockMovementsRelationManager::canViewForRecord($this->product, EditProduct::class))->toBeFalse();
});

test('rendering does not run per-row queries', function (): void {
    $receipt = StockReceipt::factory()->create();
    $sale = Sale::factory()->create();
    foreach (range(1, 12) as $i) {
        StockMovement::factory()->stockIn($receipt)->create(['product_id' => Product::factory()->create()->id]);
        movement($this->product, ['type' => StockMovementType::Sale, 'reason' => null, 'reference_type' => 'sale', 'reference_id' => $sale->id]);
    }

    DB::enableQueryLog();
    Livewire::test(ListStockMovements::class);
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($count)->toBeLessThan(40);
});

test('adjusting stock on the edit page notifies the relation manager', function (): void {
    Livewire::test(EditProduct::class, ['record' => $this->product->getKey()])
        ->callAction(TestAction::make('adjustStock')->schemaComponent('quantity_display'), [
            'mode' => StockAdjustmentMode::ChangeBy->value,
            'amount' => 2,
            'reason' => StockAdjustmentReason::CountCorrection->value,
        ])
        ->assertHasNoFormErrors()
        ->assertDispatched('stock-movements-changed');
});

test('the resource and relation manager cannot create or edit records', function (): void {
    $relationManager = Livewire::test(StockMovementsRelationManager::class, ['ownerRecord' => $this->product, 'pageClass' => EditProduct::class]);

    expect(StockMovementResource::canCreate())->toBeFalse()
        ->and($relationManager->instance()->isReadOnly())->toBeTrue();
});

test('the relation manager re-renders on the stock-movements-changed event', function (): void {
    $relationManager = Livewire::test(StockMovementsRelationManager::class, ['ownerRecord' => $this->product, 'pageClass' => EditProduct::class]);
    $late = movement($this->product);

    $relationManager->dispatch('stock-movements-changed')->assertCanSeeTableRecords([$late]);
});

test('the product filter search finds archived products by name or sku and labels them', function (): void {
    $archived = Product::factory()->create(['name' => 'Zebra Cola', 'sku' => 'ZEB-1']);
    $archived->delete();
    Product::factory()->create(['name' => 'Other thing', 'sku' => 'OTH-1']);

    $filter = Livewire::test(ListStockMovements::class)->instance()->getTable()->getFilter('product_id')->getFormField();

    expect($filter->getSearchResults('ZEB'))->toHaveKey($archived->id)
        ->and($filter->getSearchResults('Zebra'))->toHaveCount(1)
        ->and($filter->getSearchResults('nothing-matches'))->toBeEmpty();

    Livewire::test(ListStockMovements::class)
        ->filterTable('product_id', $archived->id)
        ->assertSee('Zebra Cola')
        ->filterTable('product_id', 999999)
        ->assertOk();
});
