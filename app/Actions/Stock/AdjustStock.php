<?php

declare(strict_types=1);

namespace App\Actions\Stock;

use App\Actions\Products\SaveProduct;
use App\Enums\StockAdjustmentMode;
use App\Enums\StockAdjustmentReason;
use App\Enums\StockMovementType;
use App\Exceptions\InsufficientStockException;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Applies an Owner's manual stock correction as one `adjustment` movement through ChangeStock.
 *
 * Authorizes, validates, locks the product and resolves the delta against the locked quantity, so a
 * counted quantity always wins over a stale modal. Validation errors are keyed `amount` and `note`.
 */
final class AdjustStock
{
    public const int MAX_NOTE_LENGTH = 255;

    /** Largest counted quantity accepted in set-count mode. */
    public const int MAX_COUNT = SaveProduct::MAX_INITIAL_QUANTITY;

    /** Largest absolute change that fits the signed 32-bit movement column. */
    public const int MAX_DELTA = 2147483647;

    public function __construct(
        private readonly ChangeStock $changeStock,
    ) {}

    /**
     * @throws ValidationException
     */
    public function handle(
        User $actor,
        Product $product,
        StockAdjustmentMode $mode,
        int $amount,
        StockAdjustmentReason $reason,
        ?string $note,
    ): StockMovement {
        Gate::forUser($actor)->authorize('create', StockMovement::class);

        $note = $this->normalizedNote($note);

        $this->validateInput($mode, $amount, $reason, $note);

        $movement = DB::transaction(function () use ($actor, $product, $mode, $amount, $reason, $note): StockMovement {
            $locked = Product::withTrashed()->lockForUpdate()->find($product->id);

            if ($locked === null || $locked->trashed()) {
                throw ValidationException::withMessages(['amount' => 'This product is archived or no longer exists.']);
            }

            $delta = $mode === StockAdjustmentMode::ChangeBy ? $amount : $amount - $locked->quantity;

            if ($delta === 0) {
                throw ValidationException::withMessages([
                    'amount' => $mode === StockAdjustmentMode::ChangeBy
                        ? 'The change must not be zero.'
                        : 'The counted quantity equals the current quantity ('.number_format($locked->quantity).'); nothing to adjust.',
                ]);
            }

            if (abs($delta) > self::MAX_DELTA) {
                throw ValidationException::withMessages(['amount' => 'Change is too large for one adjustment; adjust in smaller steps.']);
            }

            try {
                return $this->changeStock->handle($locked, $delta, StockMovementType::Adjustment, $actor, null, $reason, $note);
            } catch (InsufficientStockException) {
                throw ValidationException::withMessages(['amount' => 'Only '.number_format($locked->quantity).' in stock; the quantity cannot go below zero.']);
            } catch (InvalidArgumentException) {
                throw ValidationException::withMessages(['amount' => 'The resulting quantity would exceed the maximum of '.number_format(ChangeStock::MAX_QUANTITY).'.']);
            }
        });

        $product->forceFill(['quantity' => $movement->quantity_after])->syncOriginalAttribute('quantity');

        return $movement;
    }

    /**
     * @throws ValidationException
     */
    private function validateInput(StockAdjustmentMode $mode, int $amount, StockAdjustmentReason $reason, ?string $note): void
    {
        $errors = [];

        if ($note !== null && mb_strlen($note) > self::MAX_NOTE_LENGTH) {
            $errors['note'] = 'The note must not be longer than '.self::MAX_NOTE_LENGTH.' characters.';
        }

        if ($reason === StockAdjustmentReason::Other && $note === null) {
            $errors['note'] = 'A note is required when the reason is "Other".';
        }

        if ($mode === StockAdjustmentMode::SetCount) {
            if ($amount < 0 || $amount > self::MAX_COUNT) {
                $errors['amount'] = 'The counted quantity must be between 0 and '.number_format(self::MAX_COUNT).'.';
            }
        } elseif ($amount === 0) {
            $errors['amount'] = 'The change must not be zero.';
        } elseif (abs($amount) > self::MAX_DELTA) {
            $errors['amount'] = 'The change must be between -'.number_format(self::MAX_DELTA).' and '.number_format(self::MAX_DELTA).'.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function normalizedNote(?string $note): ?string
    {
        if ($note === null) {
            return null;
        }

        $note = mb_trim($note);

        return $note === '' ? null : $note;
    }
}
