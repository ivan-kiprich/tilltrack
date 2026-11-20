<?php

declare(strict_types=1);

namespace App\Actions\Sales;

use App\Actions\Stock\ChangeStock;
use App\Enums\SaleStatus;
use App\Enums\StockMovementType;
use App\Exceptions\SaleNotVoidableException;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Voids one completed sale: returns every unit not yet refunded to stock, records who, when and why, and logs it.
 *
 * Everything happens in one transaction. The sale row is locked first and its status re-checked, then the
 * products are locked in ascending id order (the shared lock order with RecordSale).
 */
final class VoidSale
{
    /** Matches the sales.void_reason string(255) column. */
    public const int MAX_REASON_LENGTH = 255;

    public function __construct(
        private readonly ChangeStock $changeStock,
    ) {}

    /**
     * Void the sale and return it refreshed.
     *
     * @throws AuthorizationException
     * @throws ValidationException Keyed `reason`.
     * @throws SaleNotVoidableException
     */
    public function handle(User $actor, Sale $sale, string $reason): Sale
    {
        Gate::forUser($actor)->authorize('void', $sale);

        $reason = mb_trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Enter a reason for voiding this sale.']);
        }

        if (mb_strlen($reason) > self::MAX_REASON_LENGTH) {
            throw ValidationException::withMessages(['reason' => 'The reason must not be longer than '.self::MAX_REASON_LENGTH.' characters.']);
        }

        DB::transaction(function () use ($actor, $sale, $reason): void {
            $locked = Sale::query()->lockForUpdate()->find($sale->id);

            if ($locked === null || $locked->status !== SaleStatus::Completed) {
                $state = $locked === null ? 'missing' : mb_strtolower($locked->status->label());

                throw new SaleNotVoidableException('Sale '.$sale->number.' is '.$state.' and can no longer be voided.');
            }

            $items = $locked->items()->orderBy('id')->get()
                ->filter(fn (SaleItem $item): bool => $item->refundableQuantity() > 0)
                ->sortBy([['product_id', 'asc'], ['id', 'asc']])
                ->values();

            $products = Product::withTrashed()
                ->whereKey($items->pluck('product_id')->unique()->all())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($items as $item) {
                /** @var Product $product */
                $product = $products->get($item->product_id);

                try {
                    $this->changeStock->handle($product, $item->refundableQuantity(), StockMovementType::Void, $actor, $locked);
                } catch (InvalidArgumentException $exception) {
                    throw new SaleNotVoidableException('Restoring stock for "'.$product->name.'" would exceed the maximum quantity.', previous: $exception);
                }
            }

            $voidedAt = now();

            $locked->forceFill([
                'status' => SaleStatus::Voided,
                'voided_at' => $voidedAt,
                'voided_by' => $actor->id,
                'void_reason' => $reason,
            ])->save();

            activity()
                ->useLog('sales')
                ->event('voided')
                ->performedOn($locked)
                ->causedBy($actor)
                ->withProperties([
                    'old' => [
                        'status' => SaleStatus::Completed->value,
                        'voided_at' => null,
                        'voided_by' => null,
                        'void_reason' => null,
                    ],
                    'attributes' => [
                        'status' => SaleStatus::Voided->value,
                        'voided_at' => $voidedAt->toIso8601String(),
                        'voided_by' => $actor->id,
                        'void_reason' => $reason,
                    ],
                ])
                ->log('voided');
        });

        return $sale->refresh();
    }
}
