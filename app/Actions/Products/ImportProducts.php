<?php

declare(strict_types=1);

namespace App\Actions\Products;

use App\Actions\Categories\SaveCategory;
use App\Actions\Stock\ChangeStock;
use App\Enums\ProductImportField;
use App\Enums\StockMovementType;
use App\Exceptions\InvalidImportFileException;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Support\Imports\FailedRow;
use App\Support\Imports\ImportResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Creates or updates products from an uploaded spreadsheet, one transaction per row.
 *
 * Invalid rows are collected and do not stop the import. Writes go through SaveCategory,
 * SaveProduct and ChangeStock (type `import`), never directly.
 */
final class ImportProducts
{
    public const int MAX_ROWS = 2000;

    private const string PRICE_PATTERN = '/^\d+(\.\d{1,2})?$/D';

    private const int MIN_QUANTITY_CHANGE = -2147483648;

    public function __construct(
        private readonly ReadImportSheet $sheet,
        private readonly SaveProduct $saveProduct,
        private readonly SaveCategory $saveCategory,
        private readonly ChangeStock $changeStock,
    ) {}

    /**
     * @param  array<string, int>  $mapping  Field value (see ProductImportField) => 0-based column index.
     *
     * @throws InvalidImportFileException When the file cannot be read or has too many rows.
     * @throws ValidationException When the mapping is incomplete or maps one column twice.
     */
    public function handle(User $actor, string $path, string $extension, array $mapping): ImportResult
    {
        Gate::forUser($actor)->authorize('import', Product::class);

        $fields = $this->validatedMapping($mapping);

        if ($this->sheet->countDataRows($path, $extension, self::MAX_ROWS) > self::MAX_ROWS) {
            throw new InvalidImportFileException('The file has more than '.number_format(self::MAX_ROWS).' rows. Split it into smaller files.');
        }

        $created = 0;
        $updated = 0;
        $failedRows = [];
        /** @var array<string, int> $seenSkus */
        $seenSkus = [];
        /** @var array<string, int> $seenNames */
        $seenNames = [];

        foreach ($this->sheet->dataRows($path, $extension) as $rowNumber => $cells) {
            if (ReadImportSheet::isEmptyRow($cells)) {
                continue;
            }

            $original = [];

            foreach ($fields as $value => $index) {
                $original[$value] = ReadImportSheet::cellToString($cells[$index] ?? null);
            }

            $errors = $this->validationErrors($cells, $fields);
            $row = $errors === [] ? $this->normalisedRow($cells, $fields) : null;

            if ($row !== null) {
                $skuKey = $row['sku'] !== null ? mb_strtolower($row['sku']) : null;
                $nameKey = mb_strtolower($row['category']."\0".$row['name']);

                if ($skuKey !== null && isset($seenSkus[$skuKey])) {
                    $errors[] = 'Duplicate SKU of row '.$seenSkus[$skuKey].'.';
                } elseif (isset($seenNames[$nameKey])) {
                    $errors[] = 'Duplicate of row '.$seenNames[$nameKey].'.';
                } else {
                    try {
                        $wasCreated = $this->importRow($actor, $row);
                        $wasCreated ? $created++ : $updated++;

                        if ($skuKey !== null) {
                            $seenSkus[$skuKey] = $rowNumber;
                        }

                        $seenNames[$nameKey] = $rowNumber;
                    } catch (ValidationException $exception) {
                        $errors = array_values(array_unique($exception->validator->errors()->all()));
                    } catch (InvalidArgumentException $exception) {
                        $errors = [$exception->getMessage()];
                    }
                }
            }

            if ($errors !== []) {
                $failedRows[] = new FailedRow($rowNumber, $errors, $original);
            }
        }

        $columns = array_values(array_filter(
            ProductImportField::templateHeaders(),
            fn (string $header): bool => array_key_exists($header, $fields),
        ));

        return new ImportResult($created, $updated, $failedRows, $columns);
    }

    /**
     * @param  array<string, int>  $mapping
     * @return array<string, int>
     *
     * @throws ValidationException
     */
    private function validatedMapping(array $mapping): array
    {
        $errors = [];
        $fields = [];

        foreach (ProductImportField::cases() as $field) {
            $index = $mapping[$field->value] ?? null;

            if ($index === null) {
                if ($field->isRequired()) {
                    $errors['mapping.'.$field->value] = 'Choose the column for '.$field->label().'.';
                }

                continue;
            }

            if (! is_int($index) || $index < 0) {
                $errors['mapping.'.$field->value] = 'The column for '.$field->label().' is invalid.';

                continue;
            }

            if (in_array($index, $fields, true)) {
                $errors['mapping.'.$field->value] = 'This column is already mapped to another field.';

                continue;
            }

            $fields[$field->value] = $index;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $fields;
    }

    /**
     * @param  list<mixed>  $cells
     * @param  array<string, int>  $fields
     * @return list<string>
     */
    private function validationErrors(array $cells, array $fields): array
    {
        $priceRules = ['required', 'numeric', 'min:0', 'max:99999999.99', 'decimal:0,2', 'regex:'.self::PRICE_PATTERN];

        $validator = Validator::make(
            $this->validationData($cells, $fields),
            [
                'name' => ['required', 'string', 'max:150'],
                'category' => ['required', 'string', 'max:100'],
                'purchase_price' => $priceRules,
                'selling_price' => $priceRules,
                'quantity' => ['nullable', 'integer', 'min:0', 'max:'.SaveProduct::MAX_INITIAL_QUANTITY],
                'sku' => ['nullable', 'string', 'max:64'],
                'low_stock_threshold' => ['nullable', 'integer', 'min:0', 'max:65535'],
            ],
            attributes: collect(ProductImportField::cases())
                ->mapWithKeys(fn (ProductImportField $field): array => [$field->value => mb_strtolower($field->label())])
                ->all(),
        );

        return $validator->errors()->all();
    }

    /**
     * Cell values as strings (null when blank), with whole spreadsheet numbers made exact.
     *
     * @param  list<mixed>  $cells
     * @param  array<string, int>  $fields
     * @return array<string, string|null>
     */
    private function validationData(array $cells, array $fields): array
    {
        $data = [];

        foreach (ProductImportField::cases() as $field) {
            if (! array_key_exists($field->value, $fields)) {
                continue;
            }

            $cell = $cells[$fields[$field->value]] ?? null;

            $text = match ($field) {
                ProductImportField::PurchasePrice, ProductImportField::SellingPrice => self::priceText($cell),
                ProductImportField::Quantity, ProductImportField::LowStockThreshold => self::integerText($cell),
                default => ReadImportSheet::cellToString($cell),
            };

            $data[$field->value] = $text === '' ? null : $text;
        }

        return $data;
    }

    /**
     * @param  list<mixed>  $cells
     * @param  array<string, int>  $fields
     * @return array{name: string, category: string, purchase_price: string, selling_price: string, quantity: int|null, sku: string|null, sku_mapped: bool, low_stock_threshold: int|null, threshold_mapped: bool}
     */
    private function normalisedRow(array $cells, array $fields): array
    {
        $data = $this->validationData($cells, $fields);

        return [
            'name' => (string) $data['name'],
            'category' => (string) $data['category'],
            'purchase_price' => (string) $data['purchase_price'],
            'selling_price' => (string) $data['selling_price'],
            'quantity' => isset($data['quantity']) ? (int) $data['quantity'] : null,
            'sku' => $data['sku'] ?? null,
            'sku_mapped' => array_key_exists('sku', $data),
            'low_stock_threshold' => isset($data['low_stock_threshold']) ? (int) $data['low_stock_threshold'] : null,
            'threshold_mapped' => array_key_exists('low_stock_threshold', $data),
        ];
    }

    /**
     * Import one validated row in its own transaction. Returns true when a product was created.
     *
     * @param  array{name: string, category: string, purchase_price: string, selling_price: string, quantity: int|null, sku: string|null, sku_mapped: bool, low_stock_threshold: int|null, threshold_mapped: bool}  $row
     *
     * @throws ValidationException
     * @throws InvalidArgumentException
     */
    private function importRow(User $actor, array $row): bool
    {
        return DB::transaction(function () use ($actor, $row): bool {
            $category = Category::query()->whereRaw('lower(name) = ?', [mb_strtolower($row['category'])])->first()
                ?? $this->saveCategory->handle($actor, null, ['name' => $row['category']]);

            $product = $this->matchProduct($row, $category->id);

            if ($product === null && $row['quantity'] === null) {
                throw ValidationException::withMessages(['quantity' => 'The quantity field is required for a new product.']);
            }

            $product = $this->saveProduct->handle($actor, $product, [
                'category_id' => $category->id,
                'name' => $row['name'],
                'sku' => $row['sku_mapped'] ? $row['sku'] : $product?->sku,
                'purchase_price' => $row['purchase_price'],
                'selling_price' => $row['selling_price'],
                'low_stock_threshold' => $row['threshold_mapped'] ? $row['low_stock_threshold'] : $product?->low_stock_threshold,
            ]);

            $wasCreated = $product->wasRecentlyCreated;

            if ($row['quantity'] !== null) {
                $this->reconcileStock($actor, $product, $row['quantity']);
            }

            return $wasCreated;
        });
    }

    /**
     * Find the product a row updates, or null when it creates one.
     *
     * @param  array{name: string, sku: string|null}  $row
     *
     * @throws ValidationException
     */
    private function matchProduct(array $row, int $categoryId): ?Product
    {
        if ($row['sku'] !== null) {
            $bySku = Product::withTrashed()->where('sku', $row['sku'])->first();

            if ($bySku?->trashed()) {
                throw ValidationException::withMessages(['sku' => 'SKU '.$row['sku'].' belongs to an archived product. Restore it first.']);
            }

            if ($bySku !== null) {
                return $bySku;
            }
        }

        $byName = $this->matchByName($row['name'], $categoryId);

        if ($byName !== null && $row['sku'] !== null && $byName->sku !== null) {
            throw ValidationException::withMessages(['sku' => 'Product "'.$byName->name.'" already has SKU '.$byName->sku.', not '.$row['sku'].'.']);
        }

        return $byName;
    }

    /**
     * Case-insensitive name match among active products, preferring the row's category.
     *
     * @throws ValidationException
     */
    private function matchByName(string $name, int $categoryId): ?Product
    {
        $candidates = Product::query()
            ->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->orderBy('id')
            ->get();

        if ($candidates->count() <= 1) {
            return $candidates->first();
        }

        return $candidates->firstWhere('category_id', $categoryId)
            ?? throw ValidationException::withMessages(['name' => 'Several products are named "'.$name.'" and none is in this category. Add a SKU to choose one.']);
    }

    /**
     * Set the stock to the row's quantity through ChangeStock, using the locked current quantity.
     *
     * @throws InvalidArgumentException
     */
    private function reconcileStock(User $actor, Product $product, int $target): void
    {
        $current = Product::query()->lockForUpdate()->findOrFail($product->id)->quantity;
        $difference = $target - $current;

        if ($difference === 0) {
            return;
        }

        if ($difference < self::MIN_QUANTITY_CHANGE) {
            throw new InvalidArgumentException('The quantity change is too large to record in one step.');
        }

        $this->changeStock->handle($product, $difference, StockMovementType::Import, $actor);
    }

    private static function priceText(mixed $cell): string
    {
        if (is_float($cell) && abs($cell - round($cell, 2)) < 0.000001) {
            return number_format($cell, 2, '.', '');
        }

        return ReadImportSheet::cellToString($cell);
    }

    private static function integerText(mixed $cell): string
    {
        if (is_float($cell) && floor($cell) === $cell && abs($cell) < 1e15) {
            return sprintf('%.0f', $cell);
        }

        return ReadImportSheet::cellToString($cell);
    }
}
