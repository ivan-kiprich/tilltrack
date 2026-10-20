<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\SaleRefundFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $sale_id
 * @property int $user_id
 * @property string $reason
 * @property string $amount
 * @property string $cost_amount
 * @property Carbon $refunded_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Sale $sale
 * @property-read User $user
 * @property-read Collection<int, SaleRefundItem> $items
 * @property-read Collection<int, StockMovement> $stockMovements
 */
#[Fillable(['sale_id', 'user_id', 'reason', 'amount', 'cost_amount', 'refunded_at'])]
final class SaleRefund extends Model
{
    /** @use HasFactory<SaleRefundFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sale_id' => 'integer',
            'user_id' => 'integer',
            'amount' => 'decimal:2',
            'cost_amount' => 'decimal:2',
            'refunded_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Sale, $this>
     */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<SaleRefundItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(SaleRefundItem::class);
    }

    /**
     * @return MorphMany<StockMovement, $this>
     */
    public function stockMovements(): MorphMany
    {
        return $this->morphMany(StockMovement::class, 'reference');
    }
}
