<?php

declare(strict_types=1);

use App\Actions\Products\SaveProduct;
use App\Enums\StockMovementType;
use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Models\Category;
use App\Models\Product;
use App\Models\SaleItem;
use App\Models\StockMovement;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Auth\Access\AuthorizationException;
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
 * @return array<string, mixed>
 */
function productFormData(Category $category, array $overrides = []): array
{
    return array_merge([
        'category_id' => $category->id,
        'name' => 'Cola',
        'sku' => null,
        'purchase_price' => '1.00',
        'selling_price' => '2.50',
        'low_stock_threshold' => null,
        'initial_quantity' => 0,
    ], $overrides);
}

test('owner lists products with category and quantity', function (): void {
    $product = Product::factory()->create(['category_id' => $this->category->id, 'quantity' => 9]);

    Livewire::test(ListProducts::class)
        ->assertCanSeeTableRecords([$product])
        ->assertTableColumnStateSet('category.name', 'Drinks', $product)
        ->assertTableColumnStateSet('quantity', 9, $product);
});

test('owner creates a product with an initial quantity and one movement', function (): void {
    Livewire::test(CreateProduct::class)
        ->fillForm(productFormData($this->category, ['name' => '  Cola  ', 'initial_quantity' => 12, 'low_stock_threshold' => 0, 'sku' => ' SKU-1 ']))
        ->call('create')
        ->assertHasNoFormErrors();

    $product = Product::query()->firstOrFail();
    expect($product->name)->toBe('Cola')
        ->and($product->quantity)->toBe(12)
        ->and($product->low_stock_threshold)->toBe(0)
        ->and($product->sku)->toBe('SKU-1');

    $movement = StockMovement::query()->sole();
    expect($movement->type)->toBe(StockMovementType::Initial)
        ->and($movement->quantity_change)->toBe(12)
        ->and($movement->user_id)->toBe($this->owner->id);
});

test('creating with zero quantity records no movement', function (): void {
    Livewire::test(CreateProduct::class)
        ->fillForm(productFormData($this->category))
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Product::query()->count())->toBe(1)
        ->and(StockMovement::query()->count())->toBe(0);
});

test('product creation is written to the products audit log with the owner as causer', function (): void {
    Livewire::test(CreateProduct::class)
        ->fillForm(productFormData($this->category, ['initial_quantity' => 3]))
        ->call('create');

    $activity = Activity::query()->where('log_name', 'products')->sole();
    expect($activity->causer_id)->toBe($this->owner->id)
        ->and(json_encode($activity->attribute_changes))->not->toContain('quantity');
});

test('required fields and bad numbers are rejected on create', function (): void {
    Livewire::test(CreateProduct::class)
        ->fillForm(['category_id' => null, 'name' => '', 'purchase_price' => '', 'selling_price' => '', 'initial_quantity' => ''])
        ->call('create')
        ->assertHasFormErrors(['category_id' => 'required', 'name' => 'required', 'purchase_price' => 'required', 'selling_price' => 'required', 'initial_quantity' => 'required']);

    Livewire::test(CreateProduct::class)
        ->fillForm(productFormData($this->category, ['initial_quantity' => -1]))
        ->call('create')
        ->assertHasFormErrors(['initial_quantity']);

    Livewire::test(CreateProduct::class)
        ->fillForm(productFormData($this->category, ['initial_quantity' => SaveProduct::MAX_INITIAL_QUANTITY + 1]))
        ->call('create')
        ->assertHasFormErrors(['initial_quantity']);

    expect(Product::query()->count())->toBe(0);
});

test('malformed prices are rejected', function (string $price): void {
    Livewire::test(CreateProduct::class)
        ->fillForm(productFormData($this->category, ['purchase_price' => $price]))
        ->call('create')
        ->assertHasFormErrors(['purchase_price']);

    expect(Product::query()->count())->toBe(0);
})->with(['+5', '.5', '5.', '1e3', '12.345', '-1', 'abc', '100000000.00']);

test('malformed price values on blur raise no exception', function (string $price): void {
    Livewire::test(CreateProduct::class)
        ->fillForm(productFormData($this->category, ['purchase_price' => '1.00']))
        ->set('data.selling_price', $price)
        ->set('data.purchase_price', $price)
        ->assertOk();
})->with(['1e3', '12.345', '.5', '1234567890123456', '1234567890123456.50', '', 'abc']);

test('the selling below purchase warning shows for well-formed amounts only', function (): void {
    $component = Livewire::test(CreateProduct::class)
        ->set('data.purchase_price', '5.00')
        ->set('data.selling_price', '4.00');
    expect($component->html())->toContain('selling price is below the purchase price');

    $component->set('data.selling_price', '6.00');
    expect($component->html())->not->toContain('selling price is below the purchase price');

    $component->set('data.selling_price', '1e1');
    expect($component->html())->not->toContain('selling price is below the purchase price');
});

test('a duplicate name in the same category is rejected case-insensitively but allowed elsewhere', function (): void {
    Product::factory()->create(['category_id' => $this->category->id, 'name' => 'Cola']);

    Livewire::test(CreateProduct::class)
        ->fillForm(productFormData($this->category, ['name' => ' cola ']))
        ->call('create')
        ->assertHasFormErrors(['name']);

    $other = Category::factory()->create();
    Livewire::test(CreateProduct::class)
        ->fillForm(productFormData($other, ['name' => 'Cola']))
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Product::query()->count())->toBe(2);
});

test('an archived product does not block its name', function (): void {
    Product::factory()->create(['category_id' => $this->category->id, 'name' => 'Cola'])->delete();

    Livewire::test(CreateProduct::class)
        ->fillForm(productFormData($this->category))
        ->call('create')
        ->assertHasNoFormErrors();
});

test('a duplicate sku is rejected', function (): void {
    Product::factory()->create(['sku' => 'ABC']);

    Livewire::test(CreateProduct::class)
        ->fillForm(productFormData($this->category, ['sku' => 'ABC']))
        ->call('create')
        ->assertHasFormErrors(['sku']);
});

test('owner edits a product and its own name and sku pass', function (): void {
    $product = Product::factory()->create(['category_id' => $this->category->id, 'name' => 'Cola', 'sku' => 'ABC', 'quantity' => 7]);

    Livewire::test(EditProduct::class, ['record' => $product->getKey()])
        ->assertSchemaStateSet(['quantity_display' => 7])
        ->fillForm(['selling_price' => '9.99', 'low_stock_threshold' => 4])
        ->call('save')
        ->assertHasNoFormErrors();

    $product->refresh();
    expect($product->selling_price)->toBe('9.99')
        ->and($product->low_stock_threshold)->toBe(4)
        ->and($product->quantity)->toBe(7)
        ->and(StockMovement::query()->count())->toBe(0);
});

test('a forged quantity on edit is ignored', function (): void {
    $product = Product::factory()->create(['category_id' => $this->category->id, 'quantity' => 7]);

    Livewire::test(EditProduct::class, ['record' => $product->getKey()])
        ->set('data.quantity', 999)
        ->set('data.initial_quantity', 999)
        ->set('data.quantity_display', 999)
        ->call('save');

    expect($product->refresh()->quantity)->toBe(7)
        ->and(StockMovement::query()->count())->toBe(0);
});

test('editing to a name taken by another product in the target category is rejected', function (): void {
    Product::factory()->create(['category_id' => $this->category->id, 'name' => 'Cola']);
    $other = Product::factory()->create(['name' => 'Fanta']);

    Livewire::test(EditProduct::class, ['record' => $other->getKey()])
        ->fillForm(['category_id' => $this->category->id, 'name' => 'cola'])
        ->call('save')
        ->assertHasFormErrors(['name']);
});

test('clearing the threshold on edit stores null', function (): void {
    $product = Product::factory()->withThreshold(3)->create(['category_id' => $this->category->id]);

    Livewire::test(EditProduct::class, ['record' => $product->getKey()])
        ->fillForm(['low_stock_threshold' => null])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($product->refresh()->low_stock_threshold)->toBeNull();
});

test('the category create option creates a category from the product page', function (): void {
    $product = Product::factory()->create(['category_id' => $this->category->id]);

    Livewire::test(EditProduct::class, ['record' => $product->getKey()])
        ->callAction(TestAction::make('createOption')->schemaComponent('category_id'), ['name' => 'Snacks'])
        ->assertHasNoErrors();

    expect(Category::query()->where('name', 'Snacks')->exists())->toBeTrue();
});

test('the category create option works on the create page and refuses duplicates', function (): void {
    Livewire::test(CreateProduct::class)
        ->callAction(TestAction::make('createOption')->schemaComponent('category_id'), ['name' => 'Snacks'])
        ->assertHasNoErrors();

    Livewire::test(CreateProduct::class)
        ->callAction(TestAction::make('createOption')->schemaComponent('category_id'), ['name' => 'snacks'])
        ->assertHasErrors();

    expect(Category::query()->where('name', 'Snacks')->count())->toBe(1);
});

test('the category create option is hidden when the policy denies', function (): void {
    $component = Livewire::test(CreateProduct::class);
    $select = $component->instance()->getSchema('form')->getComponent('category_id');

    expect($select->getAction('createOption')->isVisible())->toBeTrue();

    Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'create' && ($arguments[0] ?? null) === Category::class ? false : null);

    expect($select->getAction('createOption')->isVisible())->toBeFalse();
});

test('the category create option closure refuses when the policy denies', function (): void {
    $component = Livewire::test(CreateProduct::class);
    $select = $component->instance()->getSchema('form')->getComponent('category_id');
    $closure = $select->getCreateOptionUsing();

    Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'create' && ($arguments[0] ?? null) === Category::class ? false : null);

    expect(fn () => $closure(['name' => 'Nope']))->toThrow(AuthorizationException::class);
    expect(Category::query()->where('name', 'Nope')->exists())->toBeFalse();
});

test('a name that is blank after trimming is rejected by the form and by SaveProduct', function (string $name): void {
    Livewire::test(CreateProduct::class)
        ->fillForm(productFormData($this->category, ['name' => $name]))
        ->call('create')
        ->assertHasFormErrors(['name']);

    expect(fn () => app(SaveProduct::class)->handle($this->owner, null, [
        'category_id' => $this->category->id, 'name' => $name, 'purchase_price' => '1', 'selling_price' => '2',
    ]))->toThrow(ValidationException::class, 'The name field is required.');

    expect(Product::query()->count())->toBe(0);
})->with([
    'spaces' => '   ',
    'non-breaking spaces' => "\u{00A0}\u{00A0}",
]);

test('SaveProduct trims the name it stores', function (): void {
    $product = app(SaveProduct::class)->handle($this->owner, null, [
        'category_id' => $this->category->id, 'name' => "  Cola\u{00A0}", 'purchase_price' => '1', 'selling_price' => '2',
    ]);

    expect($product->name)->toBe('Cola');
});

test('SaveProduct refuses a staff actor', function (): void {
    $staff = User::factory()->staff()->create();

    expect(fn () => app(SaveProduct::class)->handle($staff, null, [
        'category_id' => $this->category->id, 'name' => 'X', 'purchase_price' => '1', 'selling_price' => '2',
    ]))->toThrow(AuthorizationException::class);
});

test('SaveProduct rejects a missing category', function (): void {
    expect(fn () => app(SaveProduct::class)->handle($this->owner, null, [
        'category_id' => 999999, 'name' => 'X', 'purchase_price' => '1', 'selling_price' => '2',
    ]))->toThrow(ValidationException::class);
});

test('SaveProduct rejects an out of range initial quantity', function (): void {
    expect(fn () => app(SaveProduct::class)->handle($this->owner, null, [
        'category_id' => $this->category->id, 'name' => 'X', 'purchase_price' => '1', 'selling_price' => '2',
    ], -1))->toThrow(ValidationException::class);
});

test('SaveProduct maps a unique sku violation to a sku error', function (): void {
    Product::factory()->create(['sku' => 'DUP']);

    try {
        app(SaveProduct::class)->handle($this->owner, null, [
            'category_id' => $this->category->id, 'name' => 'X', 'purchase_price' => '1', 'selling_price' => '2', 'sku' => 'DUP',
        ]);
        $this->fail('Expected ValidationException.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('sku');
    }
});

test('the product is rolled back when the initial movement fails', function (): void {
    StockMovement::creating(function (): never {
        throw new RuntimeException('boom');
    });

    expect(fn () => app(SaveProduct::class)->handle($this->owner, null, [
        'category_id' => $this->category->id, 'name' => 'Ghost', 'purchase_price' => '1', 'selling_price' => '2',
    ], 5))->toThrow(RuntimeException::class);

    expect(Product::withTrashed()->where('name', 'Ghost')->exists())->toBeFalse()
        ->and(StockMovement::query()->count())->toBe(0);
});

test('category path options are sorted and survive a parent cycle', function (): void {
    $root = Category::factory()->create(['name' => 'Aaa']);
    $child = Category::factory()->childOf($root)->create(['name' => 'Bbb']);

    expect(Category::pathOptions())->toContain('Aaa > Bbb');

    DB::table('categories')->where('id', $root->id)->update(['parent_id' => $child->id]);

    expect(Category::pathOptions())->toHaveCount(3);
});

test('seeding the demo shop adds no products audit rows', function (): void {
    app()->detectEnvironment(fn (): string => 'local');
    (new DemoSeeder(6, 2))->setContainer(app())->__invoke();

    expect(Product::query()->count())->toBeGreaterThan(0)
        ->and(Activity::query()->where('log_name', 'products')->count())->toBe(0);
});

test('staff cannot reach product create or edit pages', function (): void {
    $product = Product::factory()->create();
    $this->actingAs(User::factory()->staff()->create());

    $this->get('/admin/products/create')->assertForbidden();
    $this->get("/admin/products/{$product->id}/edit")->assertForbidden();
});

test('SaveProduct rejects a name that is taken when the form rule was bypassed', function (): void {
    Product::factory()->create(['category_id' => $this->category->id, 'name' => 'Cola']);

    expect(fn () => app(SaveProduct::class)->handle($this->owner, null, [
        'category_id' => $this->category->id, 'name' => 'cola', 'purchase_price' => '1', 'selling_price' => '2',
    ]))->toThrow(ValidationException::class);
});

test('the name rule is skipped without a category and only the category is reported', function (): void {
    Livewire::test(CreateProduct::class)
        ->fillForm(productFormData($this->category, ['category_id' => null, 'name' => 'Cola']))
        ->call('create')
        ->assertHasFormErrors(['category_id' => 'required'])
        ->assertHasNoFormErrors(['name']);
});

test('numeric price states from the client are parsed for the warning', function (): void {
    $component = Livewire::test(CreateProduct::class)
        ->set('data.purchase_price', 5)
        ->set('data.selling_price', 4.5);

    expect($component->html())->toContain('selling price is below the purchase price');
});

test('save errors from the action are shown against the form fields', function (): void {
    $racing = false;
    $calls = 0;

    DB::beforeExecuting(function (string $query) use (&$racing, &$calls): void {
        if ($racing || ! str_contains($query, 'lower(name)')) {
            return;
        }

        if (++$calls === 2) {
            $racing = true;
            Product::factory()->create(['category_id' => $this->category->id, 'name' => 'Racer']);
            $racing = false;
        }
    });

    Livewire::test(CreateProduct::class)
        ->fillForm(productFormData($this->category, ['name' => 'Racer']))
        ->call('create')
        ->assertHasFormErrors(['name']);

    expect(StockMovement::query()->count())->toBe(0);
});

test('edit reports an action level name conflict against the form', function (): void {
    $product = Product::factory()->create(['category_id' => $this->category->id, 'name' => 'Before']);
    $calls = 0;
    $racing = false;

    DB::beforeExecuting(function (string $query) use (&$racing, &$calls): void {
        if ($racing || ! str_contains($query, 'lower(name)')) {
            return;
        }

        if (++$calls === 2) {
            $racing = true;
            Product::factory()->create(['category_id' => $this->category->id, 'name' => 'Racer']);
            $racing = false;
        }
    });

    Livewire::test(EditProduct::class, ['record' => $product->getKey()])
        ->fillForm(['name' => 'Racer'])
        ->call('save')
        ->assertHasFormErrors(['name']);

    expect($product->refresh()->name)->toBe('Before');
});

test('editing the selling price leaves existing sale item prices unchanged and logs old and new values', function (): void {
    $product = Product::factory()->create(['category_id' => $this->category->id, 'selling_price' => '5.00']);
    $item = SaleItem::factory()->create(['product_id' => $product->id, 'unit_price' => '5.00']);

    Livewire::test(EditProduct::class, ['record' => $product->getKey()])
        ->fillForm(['selling_price' => '7.50'])
        ->call('save')
        ->assertHasNoFormErrors();

    $activity = Activity::query()->where('log_name', 'products')->where('event', 'updated')->latest('id')->firstOrFail();
    expect($item->refresh()->unit_price)->toBe('5.00')
        ->and($activity->attribute_changes['attributes']['selling_price'])->toBe('7.50')
        ->and($activity->attribute_changes['old']['selling_price'])->toBe('5.00');
});

test('the low stock threshold accepts 65535 and refuses 65536', function (): void {
    Livewire::test(CreateProduct::class)
        ->fillForm(productFormData($this->category, ['low_stock_threshold' => 65536]))
        ->call('create')
        ->assertHasFormErrors(['low_stock_threshold']);

    expect(Product::query()->count())->toBe(0);

    Livewire::test(CreateProduct::class)
        ->fillForm(productFormData($this->category, ['low_stock_threshold' => 65535]))
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Product::query()->sole()->low_stock_threshold)->toBe(65535);
});

test('a price with a trailing newline is refused', function (string $field): void {
    Livewire::test(CreateProduct::class)
        ->fillForm(productFormData($this->category, [$field => "5\n"]))
        ->call('create')
        ->assertHasFormErrors([$field]);

    expect(Product::query()->count())->toBe(0);
})->with(['purchase_price', 'selling_price']);
