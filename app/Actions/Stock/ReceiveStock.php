<?php

declare(strict_types=1);

namespace App\Actions\Stock;

use App\Enums\StockMovementType;
use App\Models\Product;
use App\Models\StockReceipt;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Records one delivery: a stock receipt, one `stock_in` movement per line and optional purchase price updates.
 *
 * Everything is written in one transaction; any failing line rolls back the whole receipt. Quantities
 * change only through ChangeStock. A repeated idempotency key returns the existing receipt unchanged.
 */
final class ReceiveStock
{
    /** Largest quantity accepted on one line (signed 32-bit maximum). */
    public const int MAX_LINE_QUANTITY = 2147483647;

    public const string PRICE_PATTERN = '/^\d+(\.\d{1,2})?$/D';

    public const string MAX_PRICE = '99999999.99';

    public const int MAX_NOTE_LENGTH = 255;

    public function __construct(
        private readonly ChangeStock $changeStock,
    ) {}

    /**
     * Receive the given lines and return the receipt.
     *
     * Validation errors are keyed `lines`, `lines.{index}.{field}`, `note` and `received_at`.
     * The returned receipt has `wasRecentlyCreated === false` when the key was already used.
     *
     * @param  list<array{product_id: int, quantity: int, purchase_price: string|null}>  $lines
     *
     * @throws ValidationException
     * @throws InvalidArgumentException When the idempotency key is not a UUID.
     */
    public function handle(User $actor, array $lines, ?string $note, ?CarbonInterface $receivedAt, string $idempotencyKey): StockReceipt
    {
        Gate::forUser($actor)->authorize('create', StockReceipt::class);

        if (! Str::isUuid($idempotencyKey)) {
            throw new InvalidArgumentException('The idempotency key must be a UUID.');
        }

        $note = $this->normalizedNote($note);
        $receivedAt ??= now();

        $this->validateInput($lines, $note, $receivedAt);

        $existing = $this->findByKey($idempotencyKey);

        if ($existing !== null) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($actor, $lines, $note, $receivedAt, $idempotencyKey): StockReceipt {
                $receipt = StockReceipt::query()->create([
                    'user_id' => $actor->id,
                    'idempotency_key' => $idempotencyKey,
                    'note' => $note,
                    'received_at' => $receivedAt,
                ]);

                $products = $this->lockProducts($lines);

                $this->ensureReceivable($lines, $products);

                $order = array_keys($lines);
                usort($order, fn (int $a, int $b): int => $lines[$a]['product_id'] <=> $lines[$b]['product_id']);

                foreach ($order as $index) {
                    $line = $lines[$index];
                    /** @var Product $product */
                    $product = $products->get($line['product_id']);

                    $this->applyPrice($actor, $product, $line['purchase_price']);

                    try {
                        $this->changeStock->handle($product, $line['quantity'], StockMovementType::StockIn, $actor, $receipt);
                    } catch (InvalidArgumentException) {
                        throw ValidationException::withMessages([
                            "lines.{$index}.quantity" => 'Receiving '.number_format($line['quantity']).' of "'.$product->name.'" would exceed the maximum stock of '.number_format(ChangeStock::MAX_QUANTITY).'.',
                        ]);
                    }
                }

                return $receipt;
            });
        } catch (UniqueConstraintViolationException $exception) {
            return $this->findByKey($idempotencyKey) ?? throw $exception;
        }
    }

    /**
     * Check the input shape, ranges and duplicates before anything is written.
     *
     * @param  list<array{product_id: int, quantity: int, purchase_price: string|null}>  $lines
     *
     * @throws ValidationException
     */
    private function validateInput(array $lines, ?string $note, CarbonInterface $receivedAt): void
    {
        if ($lines === []) {
            throw ValidationException::withMessages(['lines' => 'Add at least one product.']);
        }

        $errors = [];
        $seen = [];
        $duplicateIds = [];

        foreach ($lines as $index => $line) {
            $quantity = $line['quantity'];

            if ($quantity < 1 || $quantity > self::MAX_LINE_QUANTITY) {
                $errors["lines.{$index}.quantity"] = 'The quantity must be between 1 and '.number_format(self::MAX_LINE_QUANTITY).'.';
            }

            if ($line['purchase_price'] !== null && ! self::isValidPrice($line['purchase_price'])) {
                $errors["lines.{$index}.purchase_price"] = 'The purchase price must be a number from 0 to '.self::MAX_PRICE.' with at most 2 decimals.';
            }

            if (isset($seen[$line['product_id']])) {
                $duplicateIds[$index] = $line['product_id'];
            } else {
                $seen[$line['product_id']] = $index;
            }
        }

        if ($duplicateIds !== []) {
            $names = Product::withTrashed()->whereKey(array_values($duplicateIds))->pluck('name', 'id');

            foreach ($duplicateIds as $index => $productId) {
                $name = $names[$productId] ?? 'This product';
                $errors["lines.{$index}.product_id"] = '"'.$name.'" is already on line '.($seen[$productId] + 1).'. Combine the quantities on one line.';
            }
        }

        if ($note !== null && mb_strlen($note) > self::MAX_NOTE_LENGTH) {
            $errors['note'] = 'The note must not be longer than '.self::MAX_NOTE_LENGTH.' characters.';
        }

        if ($receivedAt->greaterThan(now())) {
            $errors['received_at'] = 'The received date cannot be in the future.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Lock every line product in ascending id order (the shared lock order for stock writers).
     *
     * @param  list<array{product_id: int, quantity: int, purchase_price: string|null}>  $lines
     * @return Collection<int, Product>
     */
    private function lockProducts(array $lines): Collection
    {
        $ids = array_values(array_unique(array_column($lines, 'product_id')));

        return Product::withTrashed()
            ->whereKey($ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }

    /**
     * Refuse lines whose product is missing or archived at lock time.
     *
     * @param  list<array{product_id: int, quantity: int, purchase_price: string|null}>  $lines
     * @param  Collection<int, Product>  $products
     *
     * @throws ValidationException
     */
    private function ensureReceivable(array $lines, Collection $products): void
    {
        $errors = [];

        foreach ($lines as $index => $line) {
            $product = $products->get($line['product_id']);

            if ($product === null) {
                $errors["lines.{$index}.product_id"] = 'The selected product no longer exists.';
            } elseif ($product->trashed()) {
                $errors["lines.{$index}.product_id"] = '"'.$product->name.'" is archived and cannot be received. Restore it first.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Update the purchase price on the locked product when it differs; an equal price writes nothing.
     */
    private function applyPrice(User $actor, Product $product, ?string $price): void
    {
        if ($price === null) {
            return;
        }

        Gate::forUser($actor)->authorize('update', $product);

        if (Money::toCents(self::normalizedPrice($price)) === Money::toCents($product->purchase_price)) {
            return;
        }

        $product->fill(['purchase_price' => $price])->save();
    }

    /**
     * Strip leading zeros from a valid price so it fits Money::toCents (e.g. '007.5' => '7.5').
     */
    private static function normalizedPrice(string $price): string
    {
        $integerPart = ltrim(Str::before($price, '.'), '0');

        return ($integerPart === '' ? '0' : $integerPart).(str_contains($price, '.') ? '.'.Str::after($price, '.') : '');
    }

    private function findByKey(string $idempotencyKey): ?StockReceipt
    {
        return StockReceipt::query()->where('idempotency_key', $idempotencyKey)->first();
    }

    private function normalizedNote(?string $note): ?string
    {
        if ($note === null) {
            return null;
        }

        $note = mb_trim($note);

        return $note === '' ? null : $note;
    }

    /**
     * A price is a plain non-negative decimal with up to 2 decimals and at most MAX_PRICE.
     */
    public static function isValidPrice(string $price): bool
    {
        if (preg_match(self::PRICE_PATTERN, $price) !== 1) {
            return false;
        }

        $integerPart = ltrim(Str::before($price, '.'), '0');

        if (mb_strlen($integerPart) > 15) {
            return false;
        }

        return Money::toCents(self::normalizedPrice($price)) <= Money::toCents(self::MAX_PRICE);
    }
}
