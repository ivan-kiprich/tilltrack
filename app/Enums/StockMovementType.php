<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum StockMovementType: string implements HasColor, HasLabel
{
    case Initial = 'initial';
    case StockIn = 'stock_in';
    case Sale = 'sale';
    case Void = 'void';
    case Refund = 'refund';
    case Adjustment = 'adjustment';
    case Import = 'import';

    /**
     * Get the human-readable label for the movement type.
     */
    public function label(): string
    {
        return match ($this) {
            self::Initial => 'Initial stock',
            self::StockIn => 'Stock in',
            self::Sale => 'Sale',
            self::Void => 'Void',
            self::Refund => 'Refund',
            self::Adjustment => 'Adjustment',
            self::Import => 'Import',
        };
    }

    public function getLabel(): string
    {
        return $this->label();
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Initial, self::Import => 'gray',
            self::StockIn => 'success',
            self::Sale => 'info',
            self::Void => 'danger',
            self::Refund => 'warning',
            self::Adjustment => 'primary',
        };
    }
}
