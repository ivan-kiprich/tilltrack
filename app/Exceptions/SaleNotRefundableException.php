<?php

declare(strict_types=1);

namespace App\Exceptions;

use DomainException;

/**
 * Thrown when a sale cannot be refunded: it is voided, fully refunded or missing, or restoring its stock would overflow.
 */
final class SaleNotRefundableException extends DomainException {}
