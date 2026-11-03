<?php

declare(strict_types=1);

namespace App\Actions\Categories;

use App\Models\Category;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class DeleteCategory
{
    public const string HAS_PRODUCTS = 'This category still has products (including archived ones). Move or remove them first.';

    public const string HAS_CHILDREN = 'This category has sub-categories. Move or delete them first.';

    /**
     * Delete the category unless it is in use.
     *
     * @return string|null Null when deleted, otherwise the reason the delete was refused.
     */
    public function handle(User $actor, Category $category): ?string
    {
        Gate::forUser($actor)->authorize('delete', $category);

        try {
            return DB::transaction(function () use ($category): ?string {
                Category::query()->lockForUpdate()->pluck('id');

                if ($category->children()->exists()) {
                    return self::HAS_CHILDREN;
                }

                if ($category->products()->withTrashed()->exists()) {
                    return self::HAS_PRODUCTS;
                }

                $category->delete();

                return null;
            });
        } catch (QueryException $exception) {
            // SQLSTATE 23000 / 23503: a product was inserted concurrently and the FK restricted the delete.
            if (! in_array((string) $exception->getCode(), ['23000', '23503'], true)) {
                throw $exception;
            }

            return self::HAS_PRODUCTS;
        }
    }
}
