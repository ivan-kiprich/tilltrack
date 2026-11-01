<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Sidebar groups of the Filament owner panel. Case order is the navigation order.
 */
enum AdminNavigationGroup: string implements HasLabel
{
    case Sales = 'sales';
    case Inventory = 'inventory';
    case Reports = 'reports';
    case Settings = 'settings';

    /**
     * Get the human-readable label for the group.
     */
    public function label(): string
    {
        return match ($this) {
            self::Sales => 'Sales',
            self::Inventory => 'Inventory',
            self::Reports => 'Reports',
            self::Settings => 'Settings',
        };
    }

    public function getLabel(): string
    {
        return $this->label();
    }
}
