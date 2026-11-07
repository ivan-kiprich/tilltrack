<?php

declare(strict_types=1);

use App\Actions\Products\ArchiveProducts;
use App\Actions\Products\RemoveProduct;
use App\Actions\Products\RestoreProduct;
use App\Actions\Products\SaveProduct;
use App\Enums\ProductRemovalOutcome;
use App\Enums\StockAdjustmentReason;
use App\Enums\StockMovementType;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Models\Category;
use App\Models\Product;
use App\Models\SaleItem;
use App\Models\StockMovement;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
    $this->owner = User::factory()->owner()->create();
    $this->actingAs($this->owner);
    $this->category = Category::factory()->create(['name' => 'Drinks']);
});

/**
 * Insert a non-initial movement straight into the table just before the product row is deleted,
 * simulating a concurrent writer that slipped in after the history check.
 */
function insertLateMovementBeforeProductDelete(int $productId): void
{
    $inserted = false;

    DB::beforeExecuting(function (string $query) use ($productId, &$inserted): void {
        if ($inserted || ! str_starts_with($query, 'delete from "products"')) {
            return;
        }

        $inserted = true;

        DB::table('stock_movements')->insert([
            'product_id' => $productId,
            'user_id' => null,
            'type' => StockMovementType::Adjustment->value,
            'quantity_change' => 1,
            'quantity_after' => 1,
            'reason' => 'correction',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    });
}

test('a product with only initial stock is permanently deleted with its initial movements and one audit row', function (): void {
    $product = Product::factory()->create(['category_id' => $this->category->id, 'name' => 'Cola', 'quantity' => 5]);
    StockMovement::factory()->initial()->create(['product_id' => $product->id, 'quantity_change' => 5, 'quantity_after' => 5]);

    $outcome = app(RemoveProduct::class)->handle($this->owner, $product);

    expect($outcome)->toBe(ProductRemovalOutcome::PermanentlyDeleted);
    $this->assertDatabaseMissing('products', ['id' => $product->id]);
    expect(StockMovement::query()->where('product_id', $product->id)->count())->toBe(0);

    $audit = Activity::query()->where('event', 'permanently_deleted')->sole();
    expect($audit->event)->toBe('permanently_deleted')
        ->and($audit->causer_id)->toBe($this->owner->id)
        ->and($audit->properties['outcome'])->toBe('permanently_deleted')
        ->and($audit->properties['quantity'])->toBe(5)
        ->and($audit->properties['old']['name'])->toBe('Cola');
});

test('a product with no history at all is permanently deleted', function (): void {
    $product = Product::factory()->create(['category_id' => $this->category->id]);

    expect(app(RemoveProduct::class)->handle($this->owner, $product))->toBe(ProductRemovalOutcome::PermanentlyDeleted);
    $this->assertDatabaseMissing('products', ['id' => $product->id]);
});

test('a product with a sale item is archived and keeps its history', function (): void {
    $product = Product::factory()->create(['category_id' => $this->category->id, 'name' => 'Cola']);
    $item = SaleItem::factory()->create(['product_id' => $product->id]);

    expect(app(RemoveProduct::class)->handle($this->owner, $product))->toBe(ProductRemovalOutcome::Archived);

    expect(Product::query()->whereKey($product->id)->exists())->toBeFalse()
        ->and(Product::withTrashed()->findOrFail($product->id)->trashed())->toBeTrue()
        ->and($item->fresh()->product_name)->toBe('Cola');

    $audit = Activity::query()->where('log_name', 'products')->where('event', 'deleted')->sole();
    expect($audit->properties['outcome'])->toBe('archived');
});

test('a product with any non-initial movement type is archived', function (StockMovementType $type): void {
    $product = Product::factory()->create(['category_id' => $this->category->id]);
    StockMovement::factory()->initial()->create(['product_id' => $product->id]);
    StockMovement::factory()->create([
        'product_id' => $product->id,
        'type' => $type,
        'quantity_change' => 1,
        'quantity_after' => 1,
        'reason' => $type === StockMovementType::Adjustment ? StockAdjustmentReason::Damaged : null,
        'reference_type' => null,
        'reference_id' => null,
    ]);

    expect(app(RemoveProduct::class)->handle($this->owner, $product))->toBe(ProductRemovalOutcome::Archived);
    expect(Product::withTrashed()->findOrFail($product->id)->trashed())->toBeTrue()
        ->and(StockMovement::query()->where('product_id', $product->id)->count())->toBe(2);
})->with([
    'stock in' => StockMovementType::StockIn,
    'sale' => StockMovementType::Sale,
    'void' => StockMovementType::Void,
    'refund' => StockMovementType::Refund,
    'adjustment' => StockMovementType::Adjustment,
    'import' => StockMovementType::Import,
]);

test('a real foreign key failure on an active product archives it without losing any movement', function (): void {
    $product = Product::factory()->create(['category_id' => $this->category->id, 'quantity' => 3]);
    StockMovement::factory()->initial()->create(['product_id' => $product->id, 'quantity_change' => 3, 'quantity_after' => 3]);

    insertLateMovementBeforeProductDelete($product->id);

    $outcome = app(RemoveProduct::class)->handle($this->owner, $product);

    expect($outcome)->toBe(ProductRemovalOutcome::Archived)
        ->and(Product::withTrashed()->findOrFail($product->id)->trashed())->toBeTrue()
        ->and(StockMovement::query()->where('product_id', $product->id)->where('type', StockMovementType::Initial)->count())->toBe(1);

    expect(Activity::query()->where('event', 'permanently_deleted')->count())->toBe(0)
        ->and(Activity::query()->where('event', 'deleted')->count())->toBe(1);
});

test('a real foreign key failure on an archived product refuses and leaves it archived', function (): void {
    $product = Product::factory()->create(['category_id' => $this->category->id]);
    $product->delete();
    Activity::query()->delete();

    insertLateMovementBeforeProductDelete($product->id);

    $outcome = app(RemoveProduct::class)->handle($this->owner, $product);

    expect($outcome)->toBe(RemoveProduct::ARCHIVED_HAS_HISTORY)
        ->and(Product::withTrashed()->findOrFail($product->id)->trashed())->toBeTrue()
        ->and(Activity::query()->where('event', 'permanently_deleted')->count())->toBe(0);
});

test('removing an archived product without history deletes it permanently', function (): void {
    $product = Product::factory()->create(['category_id' => $this->category->id]);
    $product->delete();

    expect(app(RemoveProduct::class)->handle($this->owner, $product->fresh() ?? Product::withTrashed()->findOrFail($product->id)))
        ->toBe(ProductRemovalOutcome::PermanentlyDeleted);
    $this->assertDatabaseMissing('products', ['id' => $product->id]);
});

test('removing an archived product with history is refused and it stays archived', function (): void {
    $product = Product::factory()->create(['category_id' => $this->category->id]);
    SaleItem::factory()->create(['product_id' => $product->id]);
    $product->delete();

    expect(app(RemoveProduct::class)->handle($this->owner, $product))->toBe(RemoveProduct::ARCHIVED_HAS_HISTORY);
    expect(Product::withTrashed()->findOrFail($product->id)->trashed())->toBeTrue();
});

test('removing a product that vanished reports not found', function (): void {
    $product = Product::factory()->create(['category_id' => $this->category->id]);
    $ghost = Product::withTrashed()->findOrFail($product->id);
    $product->forceDelete();

    expect(app(RemoveProduct::class)->handle($this->owner, $ghost))->toBe(RemoveProduct::NOT_FOUND);
});

test('a product that disappears between the failed delete and the re-read reports not found', function (): void {
    $product = Product::factory()->create(['category_id' => $this->category->id]);
    $conflicted = false;
    $removed = false;

    DB::beforeExecuting(function (string $query) use ($product, &$conflicted, &$removed): void {
        if (! $conflicted && str_starts_with($query, 'delete from "products"')) {
            $conflicted = true;
            DB::table('stock_movements')->insert([
                'product_id' => $product->id, 'type' => StockMovementType::Import->value, 'quantity_change' => 1,
                'quantity_after' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);

            return;
        }

        if ($conflicted && ! $removed && str_starts_with($query, 'select') && str_contains($query, 'from "products"')) {
            $removed = true;
            DB::table('stock_movements')->where('product_id', $product->id)->delete();
            DB::table('products')->where('id', $product->id)->delete();
        }
    });

    expect(app(RemoveProduct::class)->handle($this->owner, $product))->toBe(RemoveProduct::NOT_FOUND);
});

test('an unrelated database error during removal is rethrown', function (): void {
    $product = Product::factory()->create(['category_id' => $this->category->id]);

    DB::beforeExecuting(function (string $query): void {
        if (str_starts_with($query, 'delete from "products"')) {
            throw new QueryException('sqlite', $query, [], new PDOException('boom', 1));
        }
    });

    expect(fn () => app(RemoveProduct::class)->handle($this->owner, $product))->toThrow(QueryException::class);
    $this->assertDatabaseHas('products', ['id' => $product->id]);
});

test('staff cannot remove, restore or bulk archive through the action classes', function (): void {
    $staff = User::factory()->staff()->create();
    $product = Product::factory()->create(['category_id' => $this->category->id]);

    expect(fn () => app(RemoveProduct::class)->handle($staff, $product))->toThrow(AuthorizationException::class)
        ->and(fn () => app(RestoreProduct::class)->handle($staff, $product))->toThrow(AuthorizationException::class)
        ->and(fn () => app(ArchiveProducts::class)->handle($staff, collect([$product])))->toThrow(AuthorizationException::class);

    $this->assertNotSoftDeleted('products', ['id' => $product->id]);
});

test('an archived product can be restored with its quantity and category', function (): void {
    $product = Product::factory()->create(['category_id' => $this->category->id, 'quantity' => 7]);
    $product->delete();

    expect(app(RestoreProduct::class)->handle($this->owner, $product))->toBeNull();

    $fresh = Product::query()->findOrFail($product->id);
    expect($fresh->quantity)->toBe(7)
        ->and($fresh->category_id)->toBe($this->category->id);
});

test('restore is refused when an active product has the same name in the category, ignoring case and spaces', function (): void {
    $archived = Product::factory()->create(['category_id' => $this->category->id, 'name' => 'Cola']);
    $archived->delete();
    Product::factory()->create(['category_id' => $this->category->id, 'name' => ' cola ']);

    expect(app(RestoreProduct::class)->handle($this->owner, $archived))->toBe(RestoreProduct::NAME_TAKEN);
    expect(Product::withTrashed()->findOrFail($archived->id)->trashed())->toBeTrue();
});

test('restore is allowed when the same name exists in another category', function (): void {
    $other = Category::factory()->create(['name' => 'Snacks']);
    $archived = Product::factory()->create(['category_id' => $this->category->id, 'name' => 'Cola']);
    $archived->delete();
    Product::factory()->create(['category_id' => $other->id, 'name' => 'Cola']);

    expect(app(RestoreProduct::class)->handle($this->owner, $archived))->toBeNull();
});

test('restore works after the category was renamed', function (): void {
    $archived = Product::factory()->create(['category_id' => $this->category->id, 'name' => 'Cola']);
    $archived->delete();
    $this->category->update(['name' => 'Beverages']);

    expect(app(RestoreProduct::class)->handle($this->owner, $archived))->toBeNull();
    expect(Product::query()->findOrFail($archived->id)->category->name)->toBe('Beverages');
});

test('restore refuses an active product and a missing product', function (): void {
    $active = Product::factory()->create(['category_id' => $this->category->id]);
    expect(app(RestoreProduct::class)->handle($this->owner, $active))->toBe(RestoreProduct::NOT_ARCHIVED);

    $gone = Product::factory()->create(['category_id' => $this->category->id]);
    $ghost = Product::withTrashed()->findOrFail($gone->id);
    $gone->forceDelete();
    expect(app(RestoreProduct::class)->handle($this->owner, $ghost))->toBe(RemoveProduct::NOT_FOUND);
});

test('bulk archive archives selected products, skips archived ones and writes one audit row each', function (): void {
    $a = Product::factory()->create(['category_id' => $this->category->id]);
    $b = Product::factory()->create(['category_id' => $this->category->id]);
    $already = Product::factory()->create(['category_id' => $this->category->id]);
    $already->delete();
    Activity::query()->delete();

    $result = app(ArchiveProducts::class)->handle($this->owner, collect([$a, $b, $already]));

    expect($result)->toBe(['archived' => 2, 'skipped' => 1])
        ->and(Activity::query()->where('event', 'deleted')->count())->toBe(2);
    $this->assertSoftDeleted('products', ['id' => $a->id]);
    $this->assertSoftDeleted('products', ['id' => $b->id]);
});

test('bulk archive skips a product that vanished', function (): void {
    $gone = Product::factory()->create(['category_id' => $this->category->id]);
    $ghost = Product::withTrashed()->findOrFail($gone->id);
    $gone->forceDelete();

    expect(app(ArchiveProducts::class)->handle($this->owner, collect([$ghost])))->toBe(['archived' => 0, 'skipped' => 1]);
});

test('bulk archive from the list archives only the selected products and notifies', function (): void {
    $products = Product::factory()->count(2)->create(['category_id' => $this->category->id]);
    $kept = Product::factory()->create(['category_id' => $this->category->id]);

    Livewire::test(ListProducts::class)
        ->selectTableRecords($products->pluck('id')->all())
        ->callAction(TestAction::make('archiveProducts')->table()->bulk())
        ->assertNotified('2 product(s) archived');

    foreach ($products as $product) {
        $this->assertSoftDeleted('products', ['id' => $product->id]);
    }
    $this->assertNotSoftDeleted('products', ['id' => $kept->id]);
});

test('bulk archive notification mentions skipped archived products', function (): void {
    $active = Product::factory()->create(['category_id' => $this->category->id]);
    $archived = Product::factory()->create(['category_id' => $this->category->id]);

    $component = Livewire::test(ListProducts::class)
        ->filterTable('trashed', true)
        ->selectTableRecords([$active->id, $archived->id]);

    $archived->delete();

    $component->callAction(TestAction::make('archiveProducts')->table()->bulk())
        ->assertNotified('1 product(s) archived');
});

test('the Delete row action permanently deletes a product without history', function (): void {
    $product = Product::factory()->create(['category_id' => $this->category->id]);

    Livewire::test(ListProducts::class)
        ->assertActionExists(TestAction::make('removeProduct')->table($product), fn ($action): bool => $action->isConfirmationRequired())
        ->callAction(TestAction::make('removeProduct')->table($product))
        ->assertNotified('Product permanently deleted');

    $this->assertDatabaseMissing('products', ['id' => $product->id]);
});

test('the Delete row action archives a product with history and says so', function (): void {
    $product = Product::factory()->create(['category_id' => $this->category->id]);
    SaleItem::factory()->create(['product_id' => $product->id]);

    Livewire::test(ListProducts::class)
        ->callAction(TestAction::make('removeProduct')->table($product))
        ->assertNotified('Product archived');

    $this->assertSoftDeleted('products', ['id' => $product->id]);
});

test('the Delete row action on an archived product with history shows the refusal', function (): void {
    $product = Product::factory()->create(['category_id' => $this->category->id]);
    SaleItem::factory()->create(['product_id' => $product->id]);

    $component = Livewire::test(ListProducts::class)->filterTable('trashed', false);
    $product->delete();

    $component->callAction(TestAction::make('removeProduct')->table($product))
        ->assertNotified('Product cannot be deleted');

    $this->assertSoftDeleted('products', ['id' => $product->id]);
});

test('the Restore row action restores an archived product and reports a refusal', function (): void {
    $archived = Product::factory()->create(['category_id' => $this->category->id, 'name' => 'Cola']);
    $archived->delete();

    $component = Livewire::test(ListProducts::class)->filterTable('trashed', false);

    $component->callAction(TestAction::make('restoreProduct')->table($archived))
        ->assertNotified('Product restored');
    $this->assertNotSoftDeleted('products', ['id' => $archived->id]);

    $archived->delete();
    Product::factory()->create(['category_id' => $this->category->id, 'name' => 'Cola']);

    $component->callAction(TestAction::make('restoreProduct')->table($archived))
        ->assertNotified('Product cannot be restored');
    $this->assertSoftDeleted('products', ['id' => $archived->id]);
});

test('the Archived filter shows active, with archived and only archived rows in its three states', function (): void {
    $active = Product::factory()->create(['category_id' => $this->category->id]);
    $archived = Product::factory()->create(['category_id' => $this->category->id]);
    $archived->delete();

    Livewire::test(ListProducts::class)
        ->assertCanSeeTableRecords([$active])
        ->assertCanNotSeeTableRecords([$archived])
        ->filterTable('trashed', true)
        ->assertCanSeeTableRecords([$active, $archived])
        ->filterTable('trashed', false)
        ->assertCanSeeTableRecords([$archived])
        ->assertCanNotSeeTableRecords([$active]);
});

test('the bulk archive action is hidden only when the filter shows only archived products', function (): void {
    $active = Product::factory()->create(['category_id' => $this->category->id]);

    $component = Livewire::test(ListProducts::class);

    $component->assertActionVisible(TestAction::make('archiveProducts')->table()->bulk());

    $component->filterTable('trashed', true)
        ->assertActionVisible(TestAction::make('archiveProducts')->table()->bulk());

    $component->set('tableFilters.trashed.value', '0')
        ->assertActionHidden(TestAction::make('archiveProducts')->table()->bulk())
        ->assertCanNotSeeTableRecords([$active]);

    unset($active);
});

test('archived rows show Restore and Delete but no Edit action, and active rows show Edit', function (): void {
    $active = Product::factory()->create(['category_id' => $this->category->id]);
    $archived = Product::factory()->create(['category_id' => $this->category->id]);
    $archived->delete();

    $component = Livewire::test(ListProducts::class)->filterTable('trashed', true);

    $component
        ->assertActionVisible(TestAction::make('edit')->table($active))
        ->assertActionHidden(TestAction::make('edit')->table($archived))
        ->assertActionVisible(TestAction::make('restoreProduct')->table($archived))
        ->assertActionHidden(TestAction::make('restoreProduct')->table($active))
        ->assertActionVisible(TestAction::make('removeProduct')->table($archived));
});

test('an archived product edit URL returns 404 and has no record URL in the list', function (): void {
    $archived = Product::factory()->create(['category_id' => $this->category->id]);
    $archived->delete();

    $this->get("/admin/products/{$archived->id}/edit")->assertNotFound();

    $html = Livewire::test(ListProducts::class)->filterTable('trashed', false)->html();
    expect($html)->not->toContain("/admin/products/{$archived->id}/edit");
});

test('SaveProduct refuses to update an archived product', function (): void {
    $product = Product::factory()->create(['category_id' => $this->category->id, 'name' => 'Cola']);
    $product->delete();

    $data = [
        'category_id' => $this->category->id, 'name' => 'Renamed', 'sku' => null,
        'purchase_price' => '1.00', 'selling_price' => '2.00', 'low_stock_threshold' => null,
    ];

    expect(fn () => app(SaveProduct::class)->handle($this->owner, $product, $data))->toThrow(ValidationException::class);
    expect(Product::withTrashed()->findOrFail($product->id)->name)->toBe('Cola');
});

test('SaveProduct refuses to update a product that no longer exists', function (): void {
    $product = Product::factory()->create(['category_id' => $this->category->id]);
    $ghost = Product::withTrashed()->findOrFail($product->id);
    $product->forceDelete();

    $data = [
        'category_id' => $this->category->id, 'name' => 'Renamed', 'sku' => null,
        'purchase_price' => '1.00', 'selling_price' => '2.00', 'low_stock_threshold' => null,
    ];

    expect(fn () => app(SaveProduct::class)->handle($this->owner, $ghost, $data))->toThrow(ValidationException::class);
});

test('a stale edit page saved after the product was archived is refused and changes nothing', function (): void {
    $product = Product::factory()->create(['category_id' => $this->category->id, 'name' => 'Cola']);

    $component = Livewire::test(EditProduct::class, ['record' => $product->id]);

    $product->delete();

    $component->fillForm(['name' => 'Stale rename'])->call('save');

    expect(Product::withTrashed()->findOrFail($product->id)->name)->toBe('Cola');
    $this->assertSoftDeleted('products', ['id' => $product->id]);
});

test('archived products are excluded by default queries and sale items keep their name', function (): void {
    $product = Product::factory()->create(['category_id' => $this->category->id, 'name' => 'Cola']);
    $item = SaleItem::factory()->create(['product_id' => $product->id]);
    $product->delete();

    expect(Product::query()->whereKey($product->id)->exists())->toBeFalse()
        ->and($item->fresh()->product_name)->toBe('Cola');
});

test('archive and permanent delete audit rows are distinguishable', function (): void {
    $archived = Product::factory()->create(['category_id' => $this->category->id]);
    SaleItem::factory()->create(['product_id' => $archived->id]);
    $deleted = Product::factory()->create(['category_id' => $this->category->id]);
    Activity::query()->delete();

    app(RemoveProduct::class)->handle($this->owner, $archived);
    app(RemoveProduct::class)->handle($this->owner, $deleted);

    $outcomes = Activity::query()->where('log_name', 'products')->get()->pluck('properties.outcome')->all();
    expect($outcomes)->toEqualCanonicalizing(['archived', 'permanently_deleted']);
});

test('the removal outcome enum has a label for each case', function (ProductRemovalOutcome $outcome, string $label): void {
    expect($outcome->label())->toBe($label);
})->with([
    [ProductRemovalOutcome::PermanentlyDeleted, 'Permanently deleted'],
    [ProductRemovalOutcome::Archived, 'Archived'],
]);

/**
 * Extract the snapshot of the ListProducts component from a real page response.
 *
 * @return array<string, mixed>
 */
function snapshotFromPage(string $html): array
{
    preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);

    foreach ($matches[1] as $encoded) {
        $snapshot = json_decode(html_entity_decode($encoded, ENT_QUOTES), true, flags: JSON_THROW_ON_ERROR);

        if (str_contains($snapshot['memo']['name'], 'list-products')) {
            return $snapshot;
        }
    }

    throw new RuntimeException('ListProducts snapshot not found.');
}

test('a real livewire update request from staff with an owner snapshot is refused and changes nothing', function (): void {
    $staffVictim = Product::factory()->create(['category_id' => $this->category->id]);
    $staffArchivedVictim = Product::factory()->create(['category_id' => $this->category->id]);
    $staffArchivedVictim->delete();
    $controlVictim = Product::factory()->create(['category_id' => $this->category->id]);
    $controlArchived = Product::factory()->create(['category_id' => $this->category->id]);
    $controlArchived->delete();
    $bulkVictim = Product::factory()->create(['category_id' => $this->category->id]);

    $page = $this->get('/admin/products')->assertOk();
    $snapshot = snapshotFromPage($page->getContent());
    expect($snapshot['memo']['path'])->toBe('admin/products');

    $post = fn (array $snap, array $calls) => $this->postJson('/livewire/update', [
        'components' => [[
            'snapshot' => json_encode($snap),
            'updates' => (object) [],
            'calls' => $calls,
        ]],
    ], ['X-Livewire' => '1']);

    $rowCalls = fn (string $name, int $key): array => [
        ['path' => '', 'method' => 'mountAction', 'params' => [$name, [], ['table' => true, 'recordKey' => $key]]],
        ['path' => '', 'method' => 'callMountedAction', 'params' => []],
    ];
    $bulkCalls = fn (): array => [
        ['path' => '', 'method' => 'mountAction', 'params' => ['archiveProducts', [], ['table' => true, 'bulk' => true]]],
        ['path' => '', 'method' => 'callMountedAction', 'params' => []],
    ];

    // Control: the same payload shape succeeds for the owner on the real route.
    $post($snapshot, $rowCalls('removeProduct', $controlVictim->id))->assertSuccessful();
    $this->assertDatabaseMissing('products', ['id' => $controlVictim->id]);
    $post($snapshot, $rowCalls('restoreProduct', $controlArchived->id))->assertSuccessful();
    $this->assertNotSoftDeleted('products', ['id' => $controlArchived->id]);

    $this->actingAs(User::factory()->staff()->create());

    $post($snapshot, $rowCalls('removeProduct', $staffVictim->id))->assertForbidden();
    $post($snapshot, $rowCalls('restoreProduct', $staffArchivedVictim->id))->assertForbidden();
    $post($snapshot, $bulkCalls())->assertForbidden();

    $this->assertNotSoftDeleted('products', ['id' => $staffVictim->id]);
    $this->assertSoftDeleted('products', ['id' => $staffArchivedVictim->id]);
    $this->assertNotSoftDeleted('products', ['id' => $bulkVictim->id]);
    expect(Activity::query()->where('event', 'permanently_deleted')->where('causer_id', '!=', $this->owner->id)->count())->toBe(0);
});

test('the product policy allows the bulk abilities for the owner only', function (string $ability): void {
    expect(Gate::forUser($this->owner)->allows($ability, Product::class))->toBeTrue()
        ->and(Gate::forUser(User::factory()->staff()->create())->allows($ability, Product::class))->toBeFalse();
})->with(['deleteAny', 'restoreAny', 'forceDeleteAny']);

test('restore reports not found for a stale model whose row was permanently deleted', function (): void {
    $archived = Product::factory()->create(['category_id' => $this->category->id]);
    $archived->delete();
    DB::table('products')->where('id', $archived->id)->delete();

    expect(app(RestoreProduct::class)->handle($this->owner, $archived))->toBe(RemoveProduct::NOT_FOUND);
});

test('a raw forceDelete audit row is not labelled archived', function (): void {
    $product = Product::factory()->create(['category_id' => $this->category->id]);
    Activity::query()->delete();

    $product->forceDelete();

    $activity = Activity::query()->where('log_name', 'products')->where('event', 'deleted')->sole();
    expect($activity->properties->has('outcome'))->toBeFalse();
});
