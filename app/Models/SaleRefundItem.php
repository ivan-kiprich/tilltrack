<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\SaleRefundItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $sale_refund_id
 * @property int $sale_item_id
 * @property int $quantity
 * @property string $amount
 * @property string $cost_amount
 * @property bool $returned_to_stock
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read SaleRefund $saleRefund
 * @property-read SaleItem $saleItem
 */
#[Fillable([
    'sale_refund_id',
    'sale_item_id',
    'quantity',
    'amount',
    'cost_amount',
    'returned_to_stock',
])]
final class SaleRefundItem extends Model
{
    /** @use HasFactory<SaleRefundItemFactory> */
    use HasFactory;

    /**
     * Default attribute values, mirroring the database defaults.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'returned_to_stock' => true,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sale_refund_id' => 'integer',
            'sale_item_id' => 'integer',
            'quantity' => 'integer',
            'amount' => 'decimal:2',
            'cost_amount' => 'decimal:2',
            'returned_to_stock' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<SaleRefund, $this>
     */
    public function saleRefund(): BelongsTo
    {
        return $this->belongsTo(SaleRefund::class);
    }

    /**
     * @return BelongsTo<SaleItem, $this>
     */
    public function saleItem(): BelongsTo
    {
        return $this->belongsTo(SaleItem::class);
    }
}
