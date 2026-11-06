<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Models\Product;
use DomainException;

final class InsufficientStockException extends DomainException
{
    public function __construct(
        public readonly Product $product,
        public readonly int $requestedChange,
        public readonly int $availableQuantity,
    ) {
        parent::__construct(sprintf(
            'Not enough stock for "%s": requested %d, only %d available.',
            $product->name,
            abs($requestedChange),
            $availableQuantity,
        ));
    }
}
