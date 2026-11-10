<?php

declare(strict_types=1);

use App\Actions\Products\ImportProducts;
use App\Actions\Products\StoreFailedImportRows;
use App\Enums\StockMovementType;
use App\Exceptions\InvalidImportFileException;
use App\Filament\Resources\Products\Actions\DownloadProductTemplateAction;
use App\Filament\Resources\Products\Actions\ImportProductsAction;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Models\Category;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\Imports\FailedRow;
use App\Support\Imports\ImportResult;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

const IMPORT_HEADER = ['name', 'category', 'purchase_price', 'selling_price', 'quantity', 'sku', 'low_stock_threshold'];

beforeEach(function (): void {
    $this->owner = User::factory()->owner()->create();
    $this->actingAs($this->owner);
});

/**
 * Write rows (header first) to a temporary CSV file and return its path.
 *
 * @param  list<list<string|int|null>>  $rows
 */
function importCsv(array $rows): string
{
    $path = tempnam(sys_get_temp_dir(), 'import').'.csv';
    $handle = fopen($path, 'wb');

    foreach ($rows as $row) {
        fputcsv($handle, $row, escape: '');
    }

    fclose($handle);

    return $path;
}

/**
 * Import template-shaped rows with the template mapping.
 *
 * @param  list<list<string|int|null>>  $rows
 */
function importRows(User $actor, array $rows): ImportResult
{
    return app(ImportProducts::class)->handle($actor, importCsv([IMPORT_HEADER, ...$rows]), 'csv', array_flip(IMPORT_HEADER));
}

/**
 * @return list<string>
 */
function rowErrors(ImportResult $result, int $rowNumber): array
{
    $failed = collect($result->failedRows)->first(fn (FailedRow $row): bool => $row->rowNumber === $rowNumber);

    return $failed?->errors ?? [];
}

test('a csv import creates products, creates missing categories and reuses existing ones case-insensitively', function (): void {
    $snacks = Category::factory()->create(['name' => 'Snacks']);

    $result = app(ImportProducts::class)->handle($this->owner, base_path('tests/Fixtures/products-valid.csv'), 'csv', array_flip(IMPORT_HEADER));

    $drinks = Category::query()->where('name', 'Drinks')->sole();
    $cola = Product::query()->where('name', 'Cola')->sole();
    $chips = Product::query()->where('name', 'Chips')->sole();

    expect([$result->created, $result->updated, $result->failed()])->toBe([3, 0, 0])
        ->and(Category::query()->count())->toBe(2)
        ->and($drinks->parent_id)->toBeNull()
        ->and($cola->only(['category_id', 'sku', 'purchase_price', 'selling_price', 'quantity', 'low_stock_threshold']))
        ->toBe(['category_id' => $drinks->id, 'sku' => 'COLA-1', 'purchase_price' => '1.00', 'selling_price' => '2.50', 'quantity' => 12, 'low_stock_threshold' => null])
        ->and($chips->category_id)->toBe($snacks->id)
        ->and($chips->low_stock_threshold)->toBe(3);
});

test('a new product gets one import movement for its quantity and none for zero', function (): void {
    app(ImportProducts::class)->handle($this->owner, base_path('tests/Fixtures/products-valid.csv'), 'csv', array_flip(IMPORT_HEADER));

    $movement = StockMovement::query()->whereRelation('product', 'name', 'Cola')->sole();

    expect($movement->type)->toBe(StockMovementType::Import)
        ->and($movement->quantity_change)->toBe(12)
        ->and($movement->user_id)->toBe($this->owner->id)
        ->and(StockMovement::query()->whereRelation('product', 'name', 'Chips')->exists())->toBeFalse();
});

test('an xlsx import creates products from typed cells', function (): void {
    $result = app(ImportProducts::class)->handle($this->owner, base_path('tests/Fixtures/products-valid.xlsx'), 'xlsx', array_flip(IMPORT_HEADER));

    $chips = Product::query()->where('name', 'Chips')->sole();

    expect([$result->created, $result->failed()])->toBe([3, 0])
        ->and($chips->selling_price)->toBe('1.99')
        ->and($chips->quantity)->toBe(0)
        ->and(Product::query()->where('name', 'Cola')->value('quantity'))->toBe(12);
});

test('a row with a known sku updates that product and logs the price change', function (): void {
    $product = Product::factory()->create(['name' => 'Old name', 'sku' => 'A-1', 'selling_price' => '2.00', 'quantity' => 4]);

    $result = importRows($this->owner, [['New name', $product->category->name, '1.00', '3.00', '4', 'A-1', '']]);

    $activity = Activity::query()->where('log_name', 'products')->where('event', 'updated')->sole();

    expect([$result->created, $result->updated])->toBe([0, 1])
        ->and(Product::query()->count())->toBe(1)
        ->and($product->refresh()->name)->toBe('New name')
        ->and($activity->attribute_changes['old']['selling_price'])->toBe('2.00')
        ->and($activity->attribute_changes['attributes']['selling_price'])->toBe('3.00');
});

test('a row without sku updates the active product with the same name in another case', function (): void {
    $product = Product::factory()->create(['name' => 'Cola', 'selling_price' => '2.00']);

    $result = importRows($this->owner, [['COLA', $product->category->name, '1.00', '2.75', '', '', '']]);

    expect($result->updated)->toBe(1)
        ->and(Product::query()->count())->toBe(1)
        ->and($product->refresh()->selling_price)->toBe('2.75');
});

test('an archived product with the same name is ignored and a new product is created', function (): void {
    $archived = Product::factory()->create(['name' => 'Cola']);
    $archived->delete();

    $result = importRows($this->owner, [['Cola', $archived->category->name, '1.00', '2.00', '3', '', '']]);

    expect($result->created)->toBe(1)
        ->and(Product::query()->count())->toBe(1)
        ->and(Product::onlyTrashed()->sole()->is($archived))->toBeTrue();
});

test('a changed quantity is reconciled with an import movement of the difference', function (): void {
    $product = Product::factory()->create(['name' => 'Cola', 'quantity' => 10]);

    importRows($this->owner, [['Cola', $product->category->name, $product->purchase_price, $product->selling_price, '7', '', '']]);

    $movement = StockMovement::query()->sole();

    expect($product->refresh()->quantity)->toBe(7)
        ->and($movement->type)->toBe(StockMovementType::Import)
        ->and($movement->quantity_change)->toBe(-3)
        ->and($movement->quantity_after)->toBe(7);
});

test('an unchanged row writes no movement and no audit entry but counts as updated', function (): void {
    $product = Product::factory()->create(['name' => 'Cola', 'quantity' => 10, 'purchase_price' => '1.00', 'selling_price' => '2.00']);
    Activity::query()->delete();

    $result = importRows($this->owner, [['Cola', $product->category->name, '1.00', '2.00', '10', '', '']]);

    expect($result->updated)->toBe(1)
        ->and(StockMovement::query()->count())->toBe(0)
        ->and(Activity::query()->count())->toBe(0);
});

test('a blank quantity leaves the stock of a matched product unchanged', function (): void {
    $product = Product::factory()->create(['name' => 'Cola', 'quantity' => 10]);

    importRows($this->owner, [['Cola', $product->category->name, '1.00', '2.00', '', '', '']]);

    expect($product->refresh()->quantity)->toBe(10)
        ->and(StockMovement::query()->count())->toBe(0);
});

test('a new product without quantity fails', function (): void {
    $result = importRows($this->owner, [['Cola', 'Drinks', '1.00', '2.00', '', '', '']]);

    expect(rowErrors($result, 2))->toBe(['The quantity field is required for a new product.'])
        ->and(Product::query()->count())->toBe(0);
});

test('an unknown sku gives the name-matched product without sku that sku', function (): void {
    $product = Product::factory()->create(['name' => 'Cola', 'sku' => null]);

    importRows($this->owner, [['Cola', $product->category->name, '1.00', '2.00', '', 'NEW-1', '']]);

    expect(Product::query()->count())->toBe(1)
        ->and($product->refresh()->sku)->toBe('NEW-1');
});

test('an unknown sku fails when the name-matched product has a different sku', function (): void {
    $product = Product::factory()->create(['name' => 'Cola', 'sku' => 'OLD-1']);

    $result = importRows($this->owner, [['Cola', $product->category->name, '1.00', '2.00', '', 'NEW-1', '']]);

    expect(rowErrors($result, 2))->toBe(['Product "Cola" already has SKU OLD-1, not NEW-1.'])
        ->and($product->refresh()->sku)->toBe('OLD-1');
});

test('a name in several categories matches the product in the row category', function (): void {
    $drinks = Category::factory()->create(['name' => 'Drinks']);
    $other = Product::factory()->create(['name' => 'Cola', 'selling_price' => '2.00']);
    $inDrinks = Product::factory()->for($drinks)->create(['name' => 'Cola', 'selling_price' => '2.00']);

    importRows($this->owner, [['Cola', 'Drinks', '1.00', '9.00', '', '', '']]);

    expect($inDrinks->refresh()->selling_price)->toBe('9.00')
        ->and($other->refresh()->selling_price)->toBe('2.00');
});

test('a name in several categories none of which is the row category fails as ambiguous', function (): void {
    Product::factory()->count(2)->create(['name' => 'Cola']);

    $result = importRows($this->owner, [['Cola', 'Drinks', '1.00', '2.00', '1', '', '']]);

    expect(rowErrors($result, 2))->toBe(['Several products are named "Cola" and none is in this category. Add a SKU to choose one.'])
        ->and(Product::query()->count())->toBe(2)
        ->and(Category::query()->where('name', 'Drinks')->exists())->toBeFalse();
});

test('a sku of an archived product fails the row', function (): void {
    $archived = Product::factory()->create(['sku' => 'A-1']);
    $archived->delete();

    $result = importRows($this->owner, [['Cola', $archived->category->name, '1.00', '2.00', '1', 'A-1', '']]);

    expect(rowErrors($result, 2))->toBe(['SKU A-1 belongs to an archived product. Restore it first.'])
        ->and(Product::query()->count())->toBe(0);
});

test('invalid rows are skipped with their errors and the other rows are imported', function (array $row, string $error): void {
    $result = importRows($this->owner, [$row, ['Water', 'Drinks', '0.30', '1.00', '5', '', '']]);

    expect([$result->created, $result->failed()])->toBe([1, 1])
        ->and(rowErrors($result, 2))->toContain($error)
        ->and(Product::query()->pluck('name')->all())->toBe(['Water']);
})->with([
    'missing name' => [['', 'Drinks', '1.00', '2.00', '1', '', ''], 'The name field is required.'],
    'non-breaking space name' => [["\u{00A0}", 'Drinks', '1.00', '2.00', '1', '', ''], 'The name field is required.'],
    'non-numeric price' => [['Cola', 'Drinks', 'abc', '2.00', '1', '', ''], 'The purchase price field must be a number.'],
    'three decimals' => [['Cola', 'Drinks', '1.005', '2.00', '1', '', ''], 'The purchase price field must have 0-2 decimal places.'],
    'negative quantity' => [['Cola', 'Drinks', '1.00', '2.00', '-1', '', ''], 'The quantity field must be at least 0.'],
    'fractional quantity' => [['Cola', 'Drinks', '1.00', '2.00', '10.5', '', ''], 'The quantity field must be an integer.'],
    'threshold above 65535' => [['Cola', 'Drinks', '1.00', '2.00', '1', '', '65536'], 'The low stock threshold field must not be greater than 65535.'],
]);

test('the failed row keeps its original values and row number', function (): void {
    $result = importRows($this->owner, [['Cola', 'Drinks', 'abc', '2.00', '1', 'C-1', '']]);

    expect($result->failedRows[0]->rowNumber)->toBe(2)
        ->and($result->failedRows[0]->values)->toBe([
            'name' => 'Cola', 'category' => 'Drinks', 'purchase_price' => 'abc', 'selling_price' => '2.00',
            'quantity' => '1', 'sku' => 'C-1', 'low_stock_threshold' => '',
        ]);
});

test('a later duplicate of a row in the same file fails', function (): void {
    $result = importRows($this->owner, [
        ['Cola', 'Drinks', '1.00', '2.00', '1', 'C-1', ''],
        ['Other', 'Drinks', '1.00', '2.00', '1', 'c-1', ''],
        ['cola', 'drinks', '1.00', '2.00', '1', '', ''],
    ]);

    expect([$result->created, $result->failed()])->toBe([1, 2])
        ->and(rowErrors($result, 3))->toBe(['Duplicate SKU of row 2.'])
        ->and(rowErrors($result, 4))->toBe(['Duplicate of row 2.']);
});

test('empty rows are skipped and not counted', function (): void {
    $result = importRows($this->owner, [['', '', '', '', '', '', ''], ['Cola', 'Drinks', '1.00', '2.00', '1', '', '']]);

    expect([$result->created, $result->updated, $result->failed()])->toBe([1, 0, 0]);
});

test('a category created for a row that fails is rolled back', function (): void {
    $archived = Product::factory()->create(['sku' => 'ARCH']);
    $archived->delete();

    $result = importRows($this->owner, [['Cola', 'Brand new', '1.00', '2.00', '1', 'ARCH', '']]);

    expect($result->failed())->toBe(1)
        ->and(Category::query()->where('name', 'Brand new')->exists())->toBeFalse();
});

test('a name that already exists in the target category fails the row instead of renaming', function (): void {
    $category = Category::factory()->create(['name' => 'Drinks']);
    Product::factory()->for($category)->create(['name' => 'Cola']);
    $moved = Product::factory()->create(['name' => 'Pepsi', 'sku' => 'P-1']);

    $result = importRows($this->owner, [['Cola', 'Drinks', '1.00', '2.00', '', 'P-1', '']]);

    expect(rowErrors($result, 2))->toBe(['A product with this name already exists in this category.'])
        ->and($moved->refresh()->name)->toBe('Pepsi');
});

test('an unmapped optional column keeps the stored value', function (): void {
    $product = Product::factory()->create(['name' => 'Cola', 'sku' => 'C-1', 'low_stock_threshold' => 4]);
    $path = importCsv([['name', 'category', 'purchase_price', 'selling_price', 'quantity'], ['Cola', $product->category->name, '1.00', '2.00', '']]);

    app(ImportProducts::class)->handle($this->owner, $path, 'csv', ['name' => 0, 'category' => 1, 'purchase_price' => 2, 'selling_price' => 3, 'quantity' => 4]);

    expect($product->refresh()->only(['sku', 'low_stock_threshold']))->toBe(['sku' => 'C-1', 'low_stock_threshold' => 4]);
});

test('a mapped blank optional column clears the stored value', function (): void {
    $product = Product::factory()->create(['name' => 'Cola', 'sku' => 'C-1', 'low_stock_threshold' => 4]);

    importRows($this->owner, [['Cola', $product->category->name, '1.00', '2.00', '', '', '']]);

    expect($product->refresh()->only(['sku', 'low_stock_threshold']))->toBe(['sku' => null, 'low_stock_threshold' => null]);
});

test('an incomplete mapping or a column mapped twice is rejected before any row is read', function (array $mapping, string $key): void {
    $path = importCsv([IMPORT_HEADER, ['Cola', 'Drinks', '1.00', '2.00', '1', '', '']]);

    try {
        app(ImportProducts::class)->handle($this->owner, $path, 'csv', $mapping);
        $this->fail('Expected ValidationException.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey($key);
    }

    expect(Product::query()->count())->toBe(0);
})->with([
    'required field unmapped' => [['name' => 0, 'category' => 1, 'purchase_price' => 2, 'selling_price' => 3], 'mapping.quantity'],
    'column mapped twice' => [['name' => 0, 'category' => 1, 'purchase_price' => 2, 'selling_price' => 2, 'quantity' => 4], 'mapping.selling_price'],
]);

test('a file over the row cap is rejected and nothing is imported', function (): void {
    $rows = array_map(fn (int $i): array => ["Product {$i}", 'Drinks', '1.00', '2.00', '1', '', ''], range(1, ImportProducts::MAX_ROWS + 1));

    expect(fn () => importRows($this->owner, $rows))->toThrow(InvalidImportFileException::class, 'The file has more than 2,000 rows.');
    expect(Product::query()->count())->toBe(0);
});

test('ImportProducts refuses a staff actor', function (): void {
    $staff = User::factory()->staff()->create();

    expect(fn () => importRows($staff, [['Cola', 'Drinks', '1.00', '2.00', '1', '', '']]))->toThrow(AuthorizationException::class);
    expect(Product::query()->count())->toBe(0);
});

test('the failed rows file has the row, errors and mapped columns and neutralises formulas', function (): void {
    Storage::fake('local');

    $uuid = app(StoreFailedImportRows::class)->handle(new ImportResult(0, 0, [
        new FailedRow(3, ['The name field is required.'], ['name' => '=HYPERLINK("x")', 'category' => 'Drinks']),
    ], ['name', 'category']));

    expect(Storage::disk('local')->get(StoreFailedImportRows::pathFor($uuid)))
        ->toBe("row,errors,name,category\n3,\"The name field is required.\",\"'=HYPERLINK(\"\"x\"\")\",Drinks\n");
});

test('the owner downloads the failed rows through the signed url', function (): void {
    Storage::fake('local');
    $uuid = app(StoreFailedImportRows::class)->handle(new ImportResult(0, 0, [new FailedRow(2, ['Bad.'], ['name' => 'Cola'])], ['name']));

    $response = $this->get(URL::temporarySignedRoute('admin.products.import-failures', now()->addMinutes(30), ['file' => $uuid]));

    $response->assertOk()->assertDownload('product-import-failures.csv');
    expect($response->streamedContent())->toBe("row,errors,name\n2,Bad.,Cola\n");
});

test('the failed rows download refuses a tampered or expired signature', function (): void {
    Storage::fake('local');
    $uuid = app(StoreFailedImportRows::class)->handle(new ImportResult(0, 0, [new FailedRow(2, ['Bad.'], [])], []));
    $url = URL::temporarySignedRoute('admin.products.import-failures', now()->addMinutes(30), ['file' => $uuid]);

    $this->get($url.'x')->assertForbidden();

    $this->travel(31)->minutes();
    $this->get($url)->assertForbidden();
});

test('staff cannot download failed rows even with a valid signature', function (): void {
    Storage::fake('local');
    $uuid = app(StoreFailedImportRows::class)->handle(new ImportResult(0, 0, [new FailedRow(2, ['Bad.'], [])], []));

    $this->actingAs(User::factory()->staff()->create())
        ->get(URL::temporarySignedRoute('admin.products.import-failures', now()->addMinutes(30), ['file' => $uuid]))
        ->assertForbidden();
});

test('a missing failed rows file returns 404', function (): void {
    Storage::fake('local');

    $this->get(URL::temporarySignedRoute('admin.products.import-failures', now()->addMinutes(30), ['file' => (string) Str::uuid()]))
        ->assertNotFound();
});

test('the owner imports from the product list and is notified of the counts', function (): void {
    Livewire::test(ListProducts::class)
        ->mountAction(ImportProductsAction::class)
        ->fillForm(['file' => UploadedFile::fake()->createWithContent('products.csv', (string) file_get_contents(base_path('tests/Fixtures/products-valid.csv')))])
        ->assertSchemaStateSet(['mapping' => array_flip(IMPORT_HEADER)])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('Import finished')
        ->assertDispatched('refresh-sidebar');

    expect(Product::query()->count())->toBe(3);
});

test('a failed row in the list import sends a persistent notification with a download link', function (): void {
    Storage::fake('local');
    $csv = "name,category,purchase_price,selling_price,quantity\nCola,Drinks,abc,2.00,1\n";

    Livewire::test(ListProducts::class)
        ->mountAction(ImportProductsAction::class)
        ->fillForm(['file' => UploadedFile::fake()->createWithContent('products.csv', $csv)])
        ->callMountedAction()
        ->assertNotified('Import finished');

    expect(Storage::disk('local')->files(StoreFailedImportRows::DIRECTORY))->toHaveCount(1);
});

test('the mapping step pre-fills headers by name and requires every required field', function (): void {
    $csv = "Product Name,Category,Purchase price,Selling-Price,Qty\nCola,Drinks,1.00,2.00,1\n";

    Livewire::test(ListProducts::class)
        ->mountAction(ImportProductsAction::class)
        ->fillForm(['file' => UploadedFile::fake()->createWithContent('products.csv', $csv)])
        ->assertSchemaStateSet(['mapping' => [
            'name' => null, 'category' => 1, 'purchase_price' => 2, 'selling_price' => 3,
            'quantity' => null, 'sku' => null, 'low_stock_threshold' => null,
        ]])
        ->callMountedAction()
        ->assertHasFormErrors(['mapping.name' => 'required', 'mapping.quantity' => 'required']);

    expect(Product::query()->count())->toBe(0);
});

test('a column mapped to two fields is rejected in the mapping step', function (): void {
    Livewire::test(ListProducts::class)
        ->mountAction(ImportProductsAction::class)
        ->fillForm(['file' => UploadedFile::fake()->createWithContent('products.csv', (string) file_get_contents(base_path('tests/Fixtures/products-valid.csv')))])
        ->fillForm(['mapping' => ['selling_price' => 2]])
        ->callMountedAction()
        ->assertHasFormErrors(['mapping.selling_price']);

    expect(Product::query()->count())->toBe(0);
});

test('a non-spreadsheet upload is rejected', function (UploadedFile $file): void {
    Livewire::test(ListProducts::class)
        ->mountAction(ImportProductsAction::class)
        ->fillForm(['file' => $file])
        ->callMountedAction()
        ->assertHasFormErrors(['file']);

    expect(Product::query()->count())->toBe(0);
})->with([
    'text file' => fn () => UploadedFile::fake()->createWithContent('notes.txt', (string) file_get_contents(base_path('tests/Fixtures/not-a-spreadsheet.txt'))),
    'pdf' => fn () => UploadedFile::fake()->create('report.pdf', 10, 'application/pdf'),
    'larger than 2 MB' => fn () => UploadedFile::fake()->create('big.csv', 2049, 'text/csv'),
]);

test('an invalid upload is cleared so the column mapping stays hidden', function (): void {
    Livewire::test(ListProducts::class)
        ->mountAction(ImportProductsAction::class)
        ->fillForm(['file' => UploadedFile::fake()->createWithContent('notes.txt', 'not a spreadsheet')])
        ->assertHasFormErrors(['file'])
        ->assertSchemaStateSet(['file' => null, 'mapping' => null]);
});

test('the template download returns the expected header row', function (): void {
    Livewire::test(ListProducts::class)
        ->callAction(DownloadProductTemplateAction::class)
        ->assertFileDownloaded('product-import-template.csv', "name,category,purchase_price,selling_price,quantity,sku,low_stock_threshold\n");
});

test('staff get 403 on the product list that hosts the import actions', function (): void {
    $this->actingAs(User::factory()->staff()->create())
        ->get(route('filament.admin.resources.products.index'))
        ->assertForbidden();
});
