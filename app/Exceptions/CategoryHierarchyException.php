<?php

declare(strict_types=1);

namespace App\Exceptions;

use DomainException;

/**
 * Thrown when a category parent assignment would break the tree rules
 * (self-parent, cycle or more than the allowed nesting depth).
 */
final class CategoryHierarchyException extends DomainException {}
