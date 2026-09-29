<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum StockAdjustmentReason: string implements HasColor, HasLabel
{
    case Damaged = 'damaged';
    case LostStolen = 'lost_stolen';
    case CountCorrection = 'count_correction';
    case Other = 'other';

    /**
     * Get the human-readable label for the adjustment reason.
     */
    public function label(): string
    {
        return match ($this) {
            self::Damaged => 'Damaged',
            self::LostStolen => 'Lost / stolen',
            self::CountCorrection => 'Count correction',
            self::Other => 'Other',
        };
    }

    public function getLabel(): string
    {
        return $this->label();
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Damaged, self::LostStolen => 'danger',
            self::CountCorrection => 'info',
            self::Other => 'gray',
        };
    }
}
