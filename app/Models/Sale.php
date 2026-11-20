<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SaleStatus;
use App\Support\Money;
use Database\Factories\SaleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * Writers (5.1, 6.3, 6.4) must set user_id, voided_by, totals and status on the server,
 * never from request input. `number` is assigned by the model after insert.
 *
 * @property int $id
 * @property string|null $number
 * @property int $user_id
 * @property SaleStatus $status
 * @property string $total_amount
 * @property string $total_cost
 * @property Carbon $sold_at
 * @property string $idempotency_key
 * @property Carbon|null $voided_at
 * @property int|null $voided_by
 * @property string|null $void_reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read string $profit
 * @property-read string $refunded_amount
 * @property-read string $refunded_cost
 * @property-read User $recordedBy
 * @property-read User|null $voidedBy
 * @property-read Collection<int, SaleItem> $items
 * @property-read Collection<int, SaleRefund> $refunds
 * @property-read Collection<int, StockMovement> $stockMovements
 *
 * @method static Builder<Sale> countable()
 */
#[Fillable([
    'user_id',
    'status',
    'total_amount',
    'total_cost',
    'sold_at',
    'idempotency_key',
    'voided_at',
    'voided_by',
    'void_reason',
])]
final class Sale extends Model
{
    /** @use HasFactory<SaleFactory> */
    use HasFactory;

    /**
     * Default attribute values, mirroring the database defaults.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'completed',
    ];

    /**
     * Assign the human-readable number (S-000123) right after insert.
     *
     * Runs inside the caller's transaction, so a rollback removes the sale too.
     */
    protected static function booted(): void
    {
        self::created(static function (Sale $sale): void {
            $sale->forceFill(['number' => 'S-'.str_pad((string) $sale->id, 6, '0', STR_PAD_LEFT)])
                ->saveQuietly();
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'status' => SaleStatus::class,
            'total_amount' => 'decimal:2',
            'total_cost' => 'decimal:2',
            'sold_at' => 'datetime',
            'voided_at' => 'datetime',
            'voided_by' => 'integer',
        ];
    }

    /**
     * Lifetime profit: total - cost - sum(refund amount - refund cost), as a 2-decimal string.
     *
     * Eager-load `refunds` when listing sales to avoid one query per row.
     *
     * @return Attribute<string, never>
     */
    protected function profit(): Attribute
    {
        return Attribute::get(function (): string {
            $cents = Money::toCents((string) $this->total_amount) - Money::toCents((string) $this->total_cost);

            foreach ($this->refunds as $refund) {
                $cents -= Money::toCents((string) $refund->amount) - Money::toCents((string) $refund->cost_amount);
            }

            return Money::fromCents($cents);
        })->withoutObjectCaching();
    }

    /**
     * Sum of refund amounts, as a 2-decimal string. Eager-load `refunds` when listing.
     *
     * @return Attribute<string, never>
     */
    protected function refundedAmount(): Attribute
    {
        return Attribute::get(function (): string {
            $cents = 0;

            foreach ($this->refunds as $refund) {
                $cents += Money::toCents((string) $refund->amount);
            }

            return Money::fromCents($cents);
        })->withoutObjectCaching();
    }

    /**
     * Sum of refund costs (cost of the returned goods), as a 2-decimal string.
     *
     * @return Attribute<string, never>
     */
    protected function refundedCost(): Attribute
    {
        return Attribute::get(function (): string {
            $cents = 0;

            foreach ($this->refunds as $refund) {
                $cents += Money::toCents((string) $refund->cost_amount);
            }

            return Money::fromCents($cents);
        })->withoutObjectCaching();
    }

    /**
     * Sales that count towards figures: everything except voided.
     *
     * @param  Builder<Sale>  $query
     */
    #[Scope]
    protected function countable(Builder $query): void
    {
        $query->where('status', '!=', SaleStatus::Voided);
    }

    /**
     * Whether the sale is in a state that still allows refunds (completed or partially refunded).
     */
    public function isRefundable(): bool
    {
        return in_array($this->status, [SaleStatus::Completed, SaleStatus::PartiallyRefunded], true);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    /**
     * @return HasMany<SaleItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(SaleItem::class);
    }

    /**
     * @return HasMany<SaleRefund, $this>
     */
    public function refunds(): HasMany
    {
        return $this->hasMany(SaleRefund::class);
    }

    /**
     * @return MorphMany<StockMovement, $this>
     */
    public function stockMovements(): MorphMany
    {
        return $this->morphMany(StockMovement::class, 'reference');
    }
}
