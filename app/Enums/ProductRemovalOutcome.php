<?php

declare(strict_types=1);

namespace App\Enums;

enum ProductRemovalOutcome: string
{
    case PermanentlyDeleted = 'permanently_deleted';
    case Archived = 'archived';

    /**
     * Get the human-readable label for the outcome.
     */
    public function label(): string
    {
        return match ($this) {
            self::PermanentlyDeleted => 'Permanently deleted',
            self::Archived => 'Archived',
        };
    }
}
