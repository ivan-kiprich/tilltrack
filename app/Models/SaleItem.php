<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Money;
use Database\Factories\SaleItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $sale_id
 * @property int $product_id
 * @property string $product_name
 * @property int $quantity
 * @property string $unit_price
 * @property string $unit_cost
 * @property string $line_total
 * @property string $line_cost
 * @property int $refunded_quantity
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read string $line_profit
 * @property-read Sale $sale
 * @property-read Product $product
 * @property-read Collection<int, SaleRefundItem> $refundItems
 */
#[Fillable([
    'sale_id',
    'product_id',
    'product_name',
    'quantity',
    'unit_price',
    'unit_cost',
    'line_total',
    'line_cost',
    'refunded_quantity',
])]
final class SaleItem extends Model
{
    /** @use HasFactory<SaleItemFactory> */
    use HasFactory;

    /**
     * Default attribute values, mirroring the database defaults.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'refunded_quantity' => 0,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sale_id' => 'integer',
            'product_id' => 'integer',
            'quantity' => 'integer',
            'unit_price' => 'decimal:2',
            'unit_cost' => 'decimal:2',
            'line_total' => 'decimal:2',
            'line_cost' => 'decimal:2',
            'refunded_quantity' => 'integer',
        ];
    }

    /**
     * Gross line profit (line total - line cost), ignoring refunds, as a 2-decimal string.
     *
     * @return Attribute<string, never>
     */
    protected function lineProfit(): Attribute
    {
        return Attribute::get(
            fn (): string => Money::fromCents(Money::toCents((string) $this->line_total) - Money::toCents((string) $this->line_cost))
        )->withoutObjectCaching();
    }

    /**
     * Units of this line that can still be refunded (never below 0).
     */
    public function refundableQuantity(): int
    {
        return max(0, $this->quantity - $this->refunded_quantity);
    }

    /**
     * @return BelongsTo<Sale, $this>
     */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    /**
     * The product, including archived (soft-deleted) ones so history stays visible.
     *
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /**
     * @return HasMany<SaleRefundItem, $this>
     */
    public function refundItems(): HasMany
    {
        return $this->hasMany(SaleRefundItem::class);
    }
}
