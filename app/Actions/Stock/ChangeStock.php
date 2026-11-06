<?php

declare(strict_types=1);

namespace App\Actions\Stock;

use App\Enums\StockAdjustmentReason;
use App\Enums\StockMovementType;
use App\Exceptions\InsufficientStockException;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The only writer of products.quantity.
 *
 * Callers authorize; this action does not. Archived products are allowed so history can be corrected.
 */
final class ChangeStock
{
    /** Largest value the unsigned 32-bit quantity column can hold. */
    public const int MAX_QUANTITY = 4294967295;

    /**
     * Apply a signed quantity change and record the matching stock movement atomically.
     *
     * @throws InsufficientStockException When the change would drive the quantity below zero.
     * @throws InvalidArgumentException When the change is zero or the result exceeds the column maximum.
     */
    public function handle(
        Product $product,
        int $change,
        StockMovementType $type,
        ?User $user = null,
        ?Model $reference = null,
        ?StockAdjustmentReason $reason = null,
        ?string $note = null,
    ): StockMovement {
        if ($change === 0) {
            throw new InvalidArgumentException('A stock change must not be zero.');
        }

        return DB::transaction(function () use ($product, $change, $type, $user, $reference, $reason, $note): StockMovement {
            $locked = Product::withTrashed()->lockForUpdate()->findOrFail($product->id);

            $after = $locked->quantity + $change;

            if ($after < 0) {
                throw new InsufficientStockException($locked, $change, $locked->quantity);
            }

            if ($after > self::MAX_QUANTITY) {
                throw new InvalidArgumentException('The resulting quantity exceeds the maximum of '.self::MAX_QUANTITY.'.');
            }

            $locked->forceFill(['quantity' => $after])->save();

            $movement = new StockMovement([
                'product_id' => $locked->id,
                'user_id' => $user?->id,
                'type' => $type,
                'quantity_change' => $change,
                'quantity_after' => $after,
                'reason' => $reason,
                'note' => $note,
                'reference_type' => $reference?->getMorphClass(),
                'reference_id' => $reference?->getKey(),
            ]);
            $movement->save();

            $product->forceFill(['quantity' => $after])->syncOriginalAttribute('quantity');

            return $movement;
        });
    }
}
