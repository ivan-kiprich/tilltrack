<?php

declare(strict_types=1);

namespace App\Actions\Sales;

use App\Actions\Stock\ChangeStock;
use App\Enums\SaleStatus;
use App\Enums\StockMovementType;
use App\Exceptions\SaleNotRefundableException;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleRefund;
use App\Models\SaleRefundItem;
use App\Models\User;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Refunds some units of a sale: records the refund, optionally returns the units to stock, updates the status and logs it.
 *
 * Everything happens in one transaction. The sale row is locked first and its status re-checked, then the line
 * quantities are re-checked against the locked rows, then products are locked in ascending id order (the shared
 * lock order with RecordSale and VoidSale). Amounts come from the sale line snapshots, never current prices.
 */
final class RefundSale
{
    /** Matches the sale_refunds.reason string(255) column. */
    public const int MAX_REASON_LENGTH = 255;

    public function __construct(
        private readonly ChangeStock $changeStock,
    ) {}

    /**
     * Refund the given quantities and return the refund with its items loaded.
     *
     * @param  array<int|string, mixed>  $quantities  sale_item_id => quantity; zero entries are ignored.
     *
     * @throws AuthorizationException
     * @throws ValidationException Keyed `reason`, `lines` or `lines.{sale_item_id}`.
     * @throws SaleNotRefundableException
     */
    public function handle(User $actor, Sale $sale, array $quantities, string $reason, bool $returnToStock = true): SaleRefund
    {
        Gate::forUser($actor)->authorize('refund', $sale);

        $reason = mb_trim($reason);
        $errors = [];

        if ($reason === '') {
            $errors['reason'] = 'Enter a reason for this refund.';
        } elseif (mb_strlen($reason) > self::MAX_REASON_LENGTH) {
            $errors['reason'] = 'The reason must not be longer than '.self::MAX_REASON_LENGTH.' characters.';
        }

        $requested = $this->validateInput($quantities, $errors);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $refund = DB::transaction(function () use ($actor, $sale, $requested, $reason, $returnToStock): SaleRefund {
            $locked = Sale::query()->lockForUpdate()->find($sale->id);

            if ($locked === null || ! $locked->isRefundable()) {
                $state = $locked === null ? 'missing' : mb_strtolower($locked->status->label());

                throw new SaleNotRefundableException('Sale '.$sale->number.' is '.$state.' and can no longer be refunded.');
            }

            $oldStatus = $locked->status;
            $items = $locked->items()->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $lineErrors = [];

            foreach ($requested as $itemId => $quantity) {
                /** @var SaleItem|null $item */
                $item = $items->get($itemId);

                if ($item === null) {
                    $lineErrors['lines.'.$itemId] = 'This line does not belong to the sale.';
                } elseif ($quantity > $item->refundableQuantity()) {
                    $lineErrors['lines.'.$itemId] = 'You can refund at most '.$item->refundableQuantity().' of "'.$item->product_name.'".';
                }
            }

            if ($lineErrors !== []) {
                throw ValidationException::withMessages($lineErrors);
            }

            $amountCents = 0;
            $costCents = 0;
            $lines = [];

            foreach ($requested as $itemId => $quantity) {
                /** @var SaleItem $item */
                $item = $items->get($itemId);
                $lineAmount = Money::toCents((string) $item->unit_price) * $quantity;
                $lineCost = Money::toCents((string) $item->unit_cost) * $quantity;
                $amountCents += $lineAmount;
                $costCents += $lineCost;
                $lines[] = ['item' => $item, 'quantity' => $quantity, 'amount' => $lineAmount, 'cost' => $lineCost];
            }

            $refundedAt = now();

            $refund = new SaleRefund([
                'sale_id' => $locked->id,
                'user_id' => $actor->id,
                'reason' => $reason,
                'amount' => Money::fromCents($amountCents),
                'cost_amount' => Money::fromCents($costCents),
                'refunded_at' => $refundedAt,
            ]);
            $refund->save();

            $before = [];

            foreach ($lines as $line) {
                $item = $line['item'];
                $before[$item->id] = $item->refunded_quantity;

                $refundItem = new SaleRefundItem([
                    'sale_refund_id' => $refund->id,
                    'sale_item_id' => $item->id,
                    'quantity' => $line['quantity'],
                    'amount' => Money::fromCents($line['amount']),
                    'cost_amount' => Money::fromCents($line['cost']),
                    'returned_to_stock' => $returnToStock,
                ]);
                $refundItem->save();

                $item->forceFill(['refunded_quantity' => $item->refunded_quantity + $line['quantity']])->save();
            }

            if ($returnToStock) {
                $this->restoreStock($lines, $actor, $refund);
            }

            $newStatus = $items->every(fn (SaleItem $item): bool => $item->refundableQuantity() === 0)
                ? SaleStatus::Refunded
                : SaleStatus::PartiallyRefunded;

            $locked->forceFill(['status' => $newStatus])->save();

            activity()
                ->useLog('sales')
                ->event('refunded')
                ->performedOn($locked)
                ->causedBy($actor)
                ->withProperties([
                    'old' => [
                        'status' => $oldStatus->value,
                        'lines' => array_map(
                            fn (array $line): array => ['sale_item_id' => $line['item']->id, 'refunded_quantity' => $before[$line['item']->id]],
                            $lines,
                        ),
                    ],
                    'attributes' => [
                        'status' => $newStatus->value,
                        'refund_id' => $refund->id,
                        'amount' => $refund->amount,
                        'cost_amount' => $refund->cost_amount,
                        'reason' => $reason,
                        'refunded_at' => $refundedAt->toIso8601String(),
                        'returned_to_stock' => $returnToStock,
                        'lines' => array_map(
                            fn (array $line): array => [
                                'sale_item_id' => $line['item']->id,
                                'product_name' => $line['item']->product_name,
                                'quantity' => $line['quantity'],
                                'refunded_quantity' => $line['item']->refunded_quantity,
                            ],
                            $lines,
                        ),
                    ],
                ])
                ->log('refunded');

            return $refund;
        });

        $sale->refresh();

        return $refund->load('items');
    }

    /**
     * Normalize the input into positive sale_item_id => positive quantity, collecting errors by reference.
     *
     * @param  array<int|string, mixed>  $quantities
     * @param  array<string, string>  $errors
     * @return array<int, int>
     */
    private function validateInput(array $quantities, array &$errors): array
    {
        $requested = [];
        $hasInvalid = false;

        foreach ($quantities as $key => $value) {
            if (! is_int($key) && preg_match('/^[1-9]\d*$/D', $key) !== 1) {
                $errors['lines'] = 'Invalid sale line.';
                $hasInvalid = true;

                continue;
            }

            $itemId = (int) $key;

            if ($itemId < 1) {
                $errors['lines'] = 'Invalid sale line.';
                $hasInvalid = true;

                continue;
            }

            if (is_string($value) && preg_match('/^\d{1,9}$/D', $value) === 1) {
                $value = (int) $value;
            }

            if (! is_int($value) || $value < 0) {
                $errors['lines.'.$itemId] = 'The quantity must be a whole number.';
                $hasInvalid = true;

                continue;
            }

            if ($value > 0) {
                $requested[$itemId] = $value;
            }
        }

        if ($requested === [] && ! $hasInvalid) {
            $errors['lines'] = 'Select at least one item to refund.';
        }

        ksort($requested);

        return $requested;
    }

    /**
     * Lock the products in ascending id order, then return the refunded units to them.
     *
     * @param  list<array{item: SaleItem, quantity: int, amount: int, cost: int}>  $lines
     */
    private function restoreStock(array $lines, User $actor, SaleRefund $refund): void
    {
        $products = Product::withTrashed()
            ->whereKey(array_values(array_unique(array_map(fn (array $line): int => $line['item']->product_id, $lines))))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        usort($lines, fn (array $a, array $b): int => [$a['item']->product_id, $a['item']->id] <=> [$b['item']->product_id, $b['item']->id]);

        foreach ($lines as $line) {
            /** @var Product $product */
            $product = $products->get($line['item']->product_id);

            try {
                $this->changeStock->handle($product, $line['quantity'], StockMovementType::Refund, $actor, $refund);
            } catch (InvalidArgumentException $exception) {
                throw new SaleNotRefundableException('Restoring stock for "'.$product->name.'" would exceed the maximum quantity.', previous: $exception);
            }
        }
    }
}
