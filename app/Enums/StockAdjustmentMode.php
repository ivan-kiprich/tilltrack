<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum StockAdjustmentMode: string implements HasLabel
{
    case ChangeBy = 'change_by';
    case SetCount = 'set_count';

    /**
     * Get the human-readable label for the adjustment mode.
     */
    public function label(): string
    {
        return match ($this) {
            self::ChangeBy => 'Change by (+/-)',
            self::SetCount => 'Set counted quantity',
        };
    }

    public function getLabel(): string
    {
        return $this->label();
    }
}
