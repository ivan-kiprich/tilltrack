<?php

declare(strict_types=1);

namespace App\Exceptions;

use DomainException;

/**
 * Thrown when a sale cannot be voided: it is no longer `completed`, or restoring its stock would overflow.
 */
final class SaleNotVoidableException extends DomainException {}
