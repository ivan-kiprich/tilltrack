<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/**
 * Single definition of "active products that are low on stock or out of stock".
 */
final class LowStockAlert
{
    /**
     * Count of active products that are low or out of stock; null when settings are unavailable.
     */
    public static function count(): ?int
    {
        try {
            return Product::query()
                ->where(fn (Builder $query): Builder => self::constrain($query, true, true, false))
                ->count();
        } catch (MissingSettings|QueryException) {
            return null;
        }
    }

    /**
     * Constrain the query to active products that are low and/or out of stock (union when both).
     *
     * With $fallbackWithoutSettings the low branch degrades to per-product overrides when settings are
     * unavailable (list filters); otherwise the settings exception propagates (count returns null).
     *
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public static function constrain(Builder $query, bool $low, bool $out, bool $fallbackWithoutSettings = true): Builder
    {
        if (! $low && ! $out) {
            return $query;
        }

        $query->whereNull($query->qualifyColumn('deleted_at'));

        return $query->where(function (Builder $inner) use ($low, $out, $fallbackWithoutSettings): void {
            if ($low) {
                $inner->where(fn (Builder $q): Builder => self::lowBranch($q, $fallbackWithoutSettings));
            }

            if ($out) {
                $inner->orWhere(fn (Builder $q): Builder => $q->outOfStock());
            }
        });
    }

    /**
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    private static function lowBranch(Builder $query, bool $fallbackWithoutSettings): Builder
    {
        try {
            return $query->lowStock();
        } catch (MissingSettings|QueryException $exception) {
            if (! $fallbackWithoutSettings) {
                throw $exception;
            }

            $quantity = $query->qualifyColumn('quantity');

            return $query->where($quantity, '>', 0)
                ->whereNotNull($query->qualifyColumn('low_stock_threshold'))
                ->whereColumn($quantity, '<=', $query->qualifyColumn('low_stock_threshold'));
        }
    }
}
