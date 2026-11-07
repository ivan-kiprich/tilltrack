<?php

declare(strict_types=1);

namespace App\Actions\Products;

use App\Enums\ProductRemovalOutcome;
use App\Enums\StockMovementType;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The single home of the delete-or-archive rule.
 *
 * A product with no sale items and no stock movements other than its initial stock is permanently deleted;
 * anything with history is archived (soft-deleted) so the ledger stays intact.
 */
final class RemoveProduct
{
    public const string NOT_FOUND = 'This product no longer exists.';

    public const string ARCHIVED_HAS_HISTORY = 'This archived product has sales or stock history, so it cannot be permanently deleted. It stays archived.';

    /**
     * Permanently delete the product when it has no history, otherwise archive it.
     *
     * @return ProductRemovalOutcome|string The outcome, or the reason the removal was refused.
     */
    public function handle(User $actor, Product $product): ProductRemovalOutcome|string
    {
        Gate::forUser($actor)->authorize('delete', $product);
        Gate::forUser($actor)->authorize('forceDelete', $product);

        $wasArchived = false;

        try {
            return DB::transaction(function () use ($actor, $product, &$wasArchived): ProductRemovalOutcome|string {
                $locked = Product::withTrashed()->lockForUpdate()->find($product->id);

                if ($locked === null) {
                    return self::NOT_FOUND;
                }

                $wasArchived = $locked->trashed();

                if ($this->hasHistory($locked)) {
                    if ($wasArchived) {
                        return self::ARCHIVED_HAS_HISTORY;
                    }

                    $locked->delete();

                    return ProductRemovalOutcome::Archived;
                }

                $this->permanentlyDelete($actor, $locked);

                return ProductRemovalOutcome::PermanentlyDeleted;
            });
        } catch (QueryException $exception) {
            // SQLSTATE 23000 / 23503: a movement or sale item appeared after the history check and the FK
            // restricted the delete. The transaction rolled back, so nothing was lost.
            if (! in_array((string) $exception->getCode(), ['23000', '23503'], true)) {
                throw $exception;
            }

            return $this->archiveAfterConflict($product, $wasArchived);
        }
    }

    private function hasHistory(Product $product): bool
    {
        return $product->saleItems()->exists()
            || $product->stockMovements()->where('type', '!=', StockMovementType::Initial)->exists();
    }

    /**
     * Delete the initial-stock rows and the product, and record the audit row in the same transaction.
     */
    private function permanentlyDelete(User $actor, Product $product): void
    {
        $properties = [
            'outcome' => ProductRemovalOutcome::PermanentlyDeleted->value,
            'old' => $product->only(['name', 'category_id', 'sku', 'purchase_price', 'selling_price', 'low_stock_threshold']),
            'quantity' => $product->quantity,
        ];

        activity()->withoutLogging(function () use ($product): void {
            $product->stockMovements()->where('type', StockMovementType::Initial)->delete();
            $product->forceDelete();
        });

        activity()
            ->useLog('products')
            ->event('permanently_deleted')
            ->performedOn($product)
            ->causedBy($actor)
            ->withProperties($properties)
            ->log('permanently deleted');
    }

    /**
     * Re-read under a fresh lock after a foreign-key conflict. Active products are archived; a product
     * that was already archived is refused and left archived.
     */
    private function archiveAfterConflict(Product $product, bool $wasArchived): ProductRemovalOutcome|string
    {
        return DB::transaction(function () use ($product, $wasArchived): ProductRemovalOutcome|string {
            $locked = Product::withTrashed()->lockForUpdate()->find($product->id);

            if ($locked === null) {
                return self::NOT_FOUND;
            }

            if ($locked->trashed()) {
                return $wasArchived ? self::ARCHIVED_HAS_HISTORY : ProductRemovalOutcome::Archived;
            }

            $locked->delete();

            return ProductRemovalOutcome::Archived;
        });
    }
}
