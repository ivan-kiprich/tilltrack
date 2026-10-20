<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\StockAdjustmentReason;
use App\Enums\StockMovementType;
use Database\Factories\StockMovementFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $product_id
 * @property int|null $user_id
 * @property StockMovementType $type
 * @property int $quantity_change
 * @property int $quantity_after
 * @property StockAdjustmentReason|null $reason
 * @property string|null $note
 * @property string|null $reference_type
 * @property int|null $reference_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Product $product
 * @property-read User|null $user
 * @property-read Model|null $reference
 */
#[Fillable([
    'product_id',
    'user_id',
    'type',
    'quantity_change',
    'quantity_after',
    'reason',
    'note',
    'reference_type',
    'reference_id',
])]
final class StockMovement extends Model
{
    /** @use HasFactory<StockMovementFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'product_id' => 'integer',
            'user_id' => 'integer',
            'type' => StockMovementType::class,
            'quantity_change' => 'integer',
            'quantity_after' => 'integer',
            'reason' => StockAdjustmentReason::class,
            'reference_id' => 'integer',
        ];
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
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function reference(): MorphTo
    {
        return $this->morphTo();
    }
}
