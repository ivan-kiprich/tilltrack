<?php

declare(strict_types=1);

namespace App\Actions\Products;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class RestoreProduct
{
    public const string NOT_ARCHIVED = 'This product is not archived.';

    public const string NAME_TAKEN = 'An active product with this name already exists in this category. Rename or archive that product first.';

    /**
     * Restore an archived product, keeping its quantity and category.
     *
     * @return string|null Null when restored, otherwise the reason the restore was refused.
     */
    public function handle(User $actor, Product $product): ?string
    {
        Gate::forUser($actor)->authorize('restore', $product);

        return DB::transaction(function () use ($product): ?string {
            $locked = Product::withTrashed()->lockForUpdate()->find($product->id);

            if ($locked === null) {
                return RemoveProduct::NOT_FOUND;
            }

            if (! $locked->trashed()) {
                return self::NOT_ARCHIVED;
            }

            // The category foreign key guarantees the row exists; the lock serialises against SaveProduct.
            Category::lockExisting($locked->category_id);

            if (Product::isNameTakenInCategory($locked->name, $locked->category_id, $locked->id)) {
                return self::NAME_TAKEN;
            }

            $locked->restore();

            return null;
        });
    }
}
