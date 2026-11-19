<?php

declare(strict_types=1);

namespace App\Actions\Sales;

use App\Exceptions\InsufficientStockException;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Records a sale for the confirmation flow: wraps RecordSale, maps short stock to a line error and refuses
 * replays that belong to another user or to a different cart.
 */
final class CompleteSale
{
    public function __construct(
        private readonly RecordSale $recordSale,
    ) {}

    /**
     * @param  list<array{product_id: int, quantity: int}>  $lines
     *
     * @throws ValidationException
     */
    public function handle(User $actor, array $lines, string $idempotencyKey): Sale
    {
        try {
            $sale = $this->recordSale->handle($actor, $lines, $idempotencyKey);
        } catch (InsufficientStockException $exception) {
            throw ValidationException::withMessages([
                $this->stockErrorKey($lines, $exception->product->id) => sprintf(
                    'Not enough stock for "%s": only %d available.',
                    $exception->product->name,
                    $exception->availableQuantity,
                ),
            ]);
        }

        if (! $sale->wasRecentlyCreated) {
            $this->ensureReplayMatches($actor, $sale, $lines);
        }

        return $sale;
    }

    /**
     * @param  list<array{product_id: int, quantity: int}>  $lines
     */
    private function stockErrorKey(array $lines, int $productId): string
    {
        foreach ($lines as $index => $line) {
            if ($line['product_id'] === $productId) {
                return "lines.{$index}.quantity";
            }
        }

        return 'lines';
    }

    /**
     * @param  list<array{product_id: int, quantity: int}>  $lines
     *
     * @throws ValidationException
     */
    private function ensureReplayMatches(User $actor, Sale $sale, array $lines): void
    {
        $posted = [];

        foreach ($lines as $line) {
            $posted[$line['product_id']] = ($posted[$line['product_id']] ?? 0) + $line['quantity'];
        }

        $stored = [];

        foreach ($sale->items()->get(['product_id', 'quantity']) as $item) {
            $stored[$item->product_id] = ($stored[$item->product_id] ?? 0) + $item->quantity;
        }

        ksort($posted);
        ksort($stored);

        if ($sale->user_id !== $actor->id || $posted !== $stored) {
            throw ValidationException::withMessages([
                'idempotency_key' => 'This sale was already completed. Tap "Complete sale" again to record this cart as a new sale.',
            ]);
        }
    }
}
