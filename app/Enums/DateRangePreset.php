<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum DateRangePreset: string implements HasLabel
{
    case Today = 'today';
    case Yesterday = 'yesterday';
    case ThisWeek = 'this_week';
    case Last7Days = 'last_7_days';
    case ThisMonth = 'this_month';
    case Custom = 'custom';

    /**
     * Get the human-readable label for the preset.
     */
    public function label(): string
    {
        return match ($this) {
            self::Today => 'Today',
            self::Yesterday => 'Yesterday',
            self::ThisWeek => 'This week',
            self::Last7Days => 'Last 7 days',
            self::ThisMonth => 'This month',
            self::Custom => 'Custom range',
        };
    }

    public function getLabel(): string
    {
        return $this->label();
    }
}
