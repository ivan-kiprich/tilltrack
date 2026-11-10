<?php

declare(strict_types=1);

namespace App\Actions\Products;

use App\Actions\Stock\ChangeStock;
use App\Enums\StockMovementType;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class SaveProduct
{
    /** Largest initial quantity accepted from the form (signed 32-bit maximum). */
    public const int MAX_INITIAL_QUANTITY = 2147483647;

    /**
     * Create or update a product through the single locked write path.
     *
     * Quantity is never taken from $data; a positive $initialQuantity on create is
     * recorded through ChangeStock. The audit causer comes from the authenticated session.
     *
     * @param  array{category_id: int, name: string, sku?: string|null, purchase_price: string, selling_price: string, low_stock_threshold?: int|null}  $data
     *
     * @throws ValidationException
     */
    public function handle(User $actor, ?Product $product, array $data, int $initialQuantity = 0): Product
    {
        $product ??= new Product;
        $exists = $product->exists;

        Gate::forUser($actor)->authorize($exists ? 'update' : 'create', $exists ? $product : Product::class);

        if ($initialQuantity < 0 || $initialQuantity > self::MAX_INITIAL_QUANTITY) {
            throw ValidationException::withMessages(['initial_quantity' => 'The initial quantity must be between 0 and '.self::MAX_INITIAL_QUANTITY.'.']);
        }

        $data['name'] = mb_trim($data['name']);

        if ($data['name'] === '') {
            throw ValidationException::withMessages(['name' => 'The name field is required.']);
        }

        try {
            return DB::transaction(function () use ($actor, $product, $exists, $data, $initialQuantity): Product {
                $categoryId = (int) $data['category_id'];

                if ($exists) {
                    $current = Product::withTrashed()->lockForUpdate()->find($product->id);

                    if ($current === null || $current->trashed()) {
                        throw ValidationException::withMessages(['name' => 'This product is archived or no longer exists and cannot be edited. Restore it first.']);
                    }
                }

                if (! Category::lockExisting($categoryId)) {
                    throw ValidationException::withMessages(['category_id' => 'The selected category does not exist.']);
                }

                if (Product::isNameTakenInCategory($data['name'], $categoryId, $exists ? $product->id : null)) {
                    throw ValidationException::withMessages(['name' => 'A product with this name already exists in this category.']);
                }

                $product->fill([
                    'category_id' => $categoryId,
                    'name' => $data['name'],
                    'sku' => $data['sku'] ?? null,
                    'purchase_price' => $data['purchase_price'],
                    'selling_price' => $data['selling_price'],
                    'low_stock_threshold' => $data['low_stock_threshold'] ?? null,
                ])->save();

                if (! $exists && $initialQuantity > 0) {
                    app(ChangeStock::class)->handle($product, $initialQuantity, StockMovementType::Initial, $actor);
                }

                return $product;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['sku' => 'A product with this SKU already exists.']);
        }
    }
}
