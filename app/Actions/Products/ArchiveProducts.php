<?php

declare(strict_types=1);

namespace App\Actions\Products;

use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class ArchiveProducts
{
    /**
     * Archive the given products one by one so each gets its own audit row. Archive only, never a permanent delete.
     *
     * @param  Collection<int, Product>  $products
     * @return array{archived: int, skipped: int}
     */
    public function handle(User $actor, Collection $products): array
    {
        Gate::forUser($actor)->authorize('deleteAny', Product::class);

        foreach ($products as $product) {
            Gate::forUser($actor)->authorize('delete', $product);
        }

        $archived = 0;
        $skipped = 0;

        foreach ($products as $product) {
            $didArchive = DB::transaction(function () use ($product): bool {
                $locked = Product::withTrashed()->lockForUpdate()->find($product->id);

                if ($locked === null || $locked->trashed()) {
                    return false;
                }

                $locked->delete();

                return true;
            });

            $didArchive ? $archived++ : $skipped++;
        }

        return ['archived' => $archived, 'skipped' => $skipped];
    }
}
