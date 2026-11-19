<?php

declare(strict_types=1);

namespace App\Models;

use App\Settings\ShopSettings;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Spatie\Activitylog\Models\Activity;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/**
 * @property int $id
 * @property int $category_id
 * @property string $name
 * @property string|null $sku
 * @property string $purchase_price
 * @property string $selling_price
 * @property int $quantity
 * @property int|null $low_stock_threshold
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Category $category
 * @property-read Collection<int, StockMovement> $stockMovements
 * @property-read Collection<int, SaleItem> $saleItems
 */
#[Fillable(['category_id', 'name', 'sku', 'purchase_price', 'selling_price', 'low_stock_threshold'])]
final class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory;

    use LogsActivity;
    use SoftDeletes;

    /**
     * Default attribute values, mirroring the database defaults.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'quantity' => 0,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'category_id' => 'integer',
            'purchase_price' => 'decimal:2',
            'selling_price' => 'decimal:2',
            'quantity' => 'integer',
            'low_stock_threshold' => 'integer',
        ];
    }

    /**
     * Log catalogue fields only; quantity is excluded so stock changes write no audit row.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'category_id', 'sku', 'purchase_price', 'selling_price', 'low_stock_threshold'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('products');
    }

    /**
     * Mark soft-delete audit rows as archives; permanent deletes write their own row.
     *
     * @param  Activity  $activity
     */
    public function beforeActivityLogged(Model $activity, string $eventName): void
    {
        if ($eventName === 'deleted' && ! $this->isForceDeleting()) {
            $activity->properties = $activity->properties->put('outcome', 'archived');
        }
    }

    /**
     * Whether an active (non-archived) product in the category already has this name, ignoring case and surrounding spaces.
     */
    public static function isNameTakenInCategory(string $name, int $categoryId, ?int $ignoreId = null): bool
    {
        return self::query()
            ->where('category_id', $categoryId)
            ->whereRaw('lower(name) = ?', [mb_strtolower(mb_trim($name))])
            ->when($ignoreId !== null, fn (Builder $query): Builder => $query->whereKeyNot($ignoreId))
            ->exists();
    }

    /**
     * Trim the product name on write.
     *
     * @return Attribute<string, string>
     */
    protected function name(): Attribute
    {
        return Attribute::make(
            set: fn (string $value): string => mb_trim($value),
        );
    }

    /**
     * Trim the SKU on write and store a blank SKU as null.
     *
     * @return Attribute<string|null, string|null>
     */
    protected function sku(): Attribute
    {
        return Attribute::make(
            set: function (?string $value): ?string {
                if ($value === null) {
                    return null;
                }

                $value = mb_trim($value);

                return $value === '' ? null : $value;
            },
        );
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * @return HasMany<StockMovement, $this>
     */
    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    /**
     * @return HasMany<SaleItem, $this>
     */
    public function saleItems(): HasMany
    {
        return $this->hasMany(SaleItem::class);
    }

    /**
     * The shop-wide low-stock threshold, read fresh on every call.
     *
     * Resolved from ShopSettings on each call (never cached), so a saved
     * change applies immediately to already-loaded instances.
     */
    public static function globalLowStockThreshold(): int
    {
        return app(ShopSettings::class)->low_stock_threshold;
    }

    /**
     * The shop-wide threshold, or null when settings are missing or unreadable.
     */
    public static function globalLowStockThresholdOrNull(): ?int
    {
        try {
            return self::globalLowStockThreshold();
        } catch (MissingSettings) {
            return null;
        } catch (QueryException $exception) {
            Log::warning('Shop settings could not be read for the low-stock threshold.', [
                'exception' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Limit the query to products whose name contains the term, case-insensitively and literally.
     *
     * @param  Builder<Product>  $query
     */
    #[Scope]
    protected function matchingName(Builder $query, string $term): void
    {
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($term));

        $query->whereRaw("lower(name) like ? escape '!'", ['%'.$escaped.'%']);
    }

    /**
     * Limit the query to products in the category or any of its descendants.
     *
     * @param  Builder<Product>  $query
     */
    #[Scope]
    protected function inCategoryTree(Builder $query, Category $category): void
    {
        $query->whereIn('category_id', $category->selfAndDescendantIds());
    }

    /**
     * The product's own threshold when set (0 is a real value), otherwise the global one.
     */
    public function effectiveLowStockThreshold(): int
    {
        return $this->low_stock_threshold ?? self::globalLowStockThreshold();
    }

    public function isOutOfStock(): bool
    {
        return $this->quantity === 0;
    }

    public function isLowStock(): bool
    {
        return $this->quantity > 0 && $this->quantity <= $this->effectiveLowStockThreshold();
    }

    /**
     * Limit the query to products that are in stock but at or below their threshold.
     *
     * @param  Builder<Product>  $query
     */
    #[Scope]
    protected function lowStock(Builder $query): void
    {
        $quantity = $query->qualifyColumn('quantity');
        $threshold = $query->qualifyColumn('low_stock_threshold');
        $global = self::globalLowStockThreshold();

        $query->where(function (Builder $query) use ($quantity, $threshold, $global): void {
            $query->where($quantity, '>', 0)
                ->where(function (Builder $query) use ($quantity, $threshold, $global): void {
                    $query->whereColumn($quantity, '<=', $threshold)
                        ->orWhere(function (Builder $query) use ($quantity, $threshold, $global): void {
                            $query->whereNull($threshold)->where($quantity, '<=', $global);
                        });
                });
        });
    }

    /**
     * Limit the query to products with no stock left.
     *
     * @param  Builder<Product>  $query
     */
    #[Scope]
    protected function outOfStock(Builder $query): void
    {
        $query->where($query->qualifyColumn('quantity'), 0);
    }
}
