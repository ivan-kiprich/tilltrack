<?php

declare(strict_types=1);

namespace App\Actions\Sales;

use App\Actions\Stock\ChangeStock;
use App\Enums\SaleStatus;
use App\Enums\StockMovementType;
use App\Exceptions\InsufficientStockException;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use App\Support\Money;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Records one sale: the sale, a price-snapshot item per line and one `sale` stock movement per line.
 *
 * Everything is written in one transaction; any failing line rolls back the whole sale. Prices, totals,
 * user and time are owned by the server. A repeated idempotency key returns the existing sale unchanged.
 */
final class RecordSale
{
    /** Largest quantity accepted on one line (signed 32-bit maximum). */
    public const int MAX_LINE_QUANTITY = 2147483647;

    /** Largest line or sale amount in cents (99,999,999.99), matching the decimal(10,2) columns. */
    public const int MAX_AMOUNT_CENTS = 9999999999;

    public function __construct(
        private readonly ChangeStock $changeStock,
    ) {}

    /**
     * Record the sale for the given lines and return it.
     *
     * Validation errors are keyed `lines` and `lines.{index}.{field}`. Insufficient stock propagates as
     * InsufficientStockException. The returned sale has `wasRecentlyCreated === false` when the key was already used.
     *
     * @param  list<array{product_id: int, quantity: int}>  $lines
     *
     * @throws ValidationException
     * @throws InsufficientStockException
     * @throws InvalidArgumentException When the idempotency key is not a UUID.
     */
    public function handle(User $actor, array $lines, string $idempotencyKey): Sale
    {
        Gate::forUser($actor)->authorize('create', Sale::class);

        if (! Str::isUuid($idempotencyKey)) {
            throw new InvalidArgumentException('The idempotency key must be a UUID.');
        }

        $this->validateInput($lines);

        $existing = $this->findByKey($idempotencyKey);

        if ($existing !== null) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($actor, $lines, $idempotencyKey): Sale {
                $sale = Sale::query()->create([
                    'user_id' => $actor->id,
                    'status' => SaleStatus::Completed,
                    'total_amount' => '0.00',
                    'total_cost' => '0.00',
                    'sold_at' => now(),
                    'idempotency_key' => $idempotencyKey,
                ]);

                $products = $this->lockProducts($lines);

                $this->ensureNotArchivedOrMissing($lines, $products);
                $this->ensureStock($lines, $products);
                $amounts = $this->computeAmounts($lines, $products);

                foreach ($lines as $index => $line) {
                    /** @var Product $product */
                    $product = $products->get($line['product_id']);

                    SaleItem::query()->create([
                        'sale_id' => $sale->id,
                        'product_id' => $product->id,
                        'product_name' => $product->name,
                        'quantity' => $line['quantity'],
                        'unit_price' => $product->selling_price,
                        'unit_cost' => $product->purchase_price,
                        'line_total' => Money::fromCents($amounts['lines'][$index]['total']),
                        'line_cost' => Money::fromCents($amounts['lines'][$index]['cost']),
                    ]);
                }

                $sale->forceFill([
                    'total_amount' => Money::fromCents($amounts['total']),
                    'total_cost' => Money::fromCents($amounts['cost']),
                ])->save();

                $order = array_keys($lines);
                usort($order, fn (int $a, int $b): int => $lines[$a]['product_id'] <=> $lines[$b]['product_id']);

                foreach ($order as $index) {
                    $line = $lines[$index];
                    /** @var Product $product */
                    $product = $products->get($line['product_id']);

                    $this->changeStock->handle($product, -$line['quantity'], StockMovementType::Sale, $actor, $sale);
                }

                return $sale;
            });
        } catch (UniqueConstraintViolationException $exception) {
            return $this->findByKey($idempotencyKey) ?? throw $exception;
        }
    }

    /**
     * Check the input shape, ranges and duplicates before anything is written.
     *
     * @param  list<array{product_id: int, quantity: int}>  $lines
     *
     * @throws ValidationException
     */
    private function validateInput(array $lines): void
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

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Lock every line product in ascending id order (the shared lock order for stock writers).
     *
     * @param  list<array{product_id: int, quantity: int}>  $lines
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
     * @param  list<array{product_id: int, quantity: int}>  $lines
     * @param  Collection<int, Product>  $products
     *
     * @throws ValidationException
     */
    private function ensureNotArchivedOrMissing(array $lines, Collection $products): void
    {
        $errors = [];

        foreach ($lines as $index => $line) {
            $product = $products->get($line['product_id']);

            if ($product === null) {
                $errors["lines.{$index}.product_id"] = 'The selected product no longer exists.';
            } elseif ($product->trashed()) {
                $errors["lines.{$index}.product_id"] = '"'.$product->name.'" is archived and cannot be sold. Restore it first.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Check every line against the locked stock before any write; the first short product by id wins.
     *
     * @param  list<array{product_id: int, quantity: int}>  $lines
     * @param  Collection<int, Product>  $products
     *
     * @throws InsufficientStockException
     */
    private function ensureStock(array $lines, Collection $products): void
    {
        $order = array_keys($lines);
        usort($order, fn (int $a, int $b): int => $lines[$a]['product_id'] <=> $lines[$b]['product_id']);

        foreach ($order as $index) {
            $line = $lines[$index];
            /** @var Product $product */
            $product = $products->get($line['product_id']);

            if ($line['quantity'] > $product->quantity) {
                throw new InsufficientStockException($product, -$line['quantity'], $product->quantity);
            }
        }
    }

    /**
     * Compute line and sale amounts in cents, refusing amounts the decimal(10,2) columns cannot hold.
     *
     * @param  list<array{product_id: int, quantity: int}>  $lines
     * @param  Collection<int, Product>  $products
     * @return array{lines: array<int, array{total: int, cost: int}>, total: int, cost: int}
     *
     * @throws ValidationException
     */
    private function computeAmounts(array $lines, Collection $products): array
    {
        $result = ['lines' => [], 'total' => 0, 'cost' => 0];

        foreach ($lines as $index => $line) {
            /** @var Product $product */
            $product = $products->get($line['product_id']);
            $priceCents = Money::toCents($product->selling_price);
            $costCents = Money::toCents($product->purchase_price);

            if ($this->exceedsLimit($priceCents, $line['quantity']) || $this->exceedsLimit($costCents, $line['quantity'])) {
                throw ValidationException::withMessages([
                    "lines.{$index}.quantity" => 'The amount for "'.$product->name.'" is too large.',
                ]);
            }

            $total = $priceCents * $line['quantity'];
            $cost = $costCents * $line['quantity'];

            $result['lines'][$index] = ['total' => $total, 'cost' => $cost];
            $result['total'] += $total;
            $result['cost'] += $cost;
        }

        if ($result['total'] > self::MAX_AMOUNT_CENTS || $result['cost'] > self::MAX_AMOUNT_CENTS) {
            throw ValidationException::withMessages(['lines' => 'The sale total is too large.']);
        }

        return $result;
    }

    /**
     * Whether unit cents times quantity exceeds the amount limit, without overflowing an int.
     */
    private function exceedsLimit(int $unitCents, int $quantity): bool
    {
        return $unitCents > 0 && $quantity > intdiv(self::MAX_AMOUNT_CENTS, $unitCents);
    }

    private function findByKey(string $idempotencyKey): ?Sale
    {
        return Sale::query()->where('idempotency_key', $idempotencyKey)->first();
    }
}
