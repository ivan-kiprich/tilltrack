<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Currencies the shop can use as its default. Only the ISO 4217 code is stored.
 */
enum Currency: string implements HasLabel
{
    case Usd = 'USD';
    case Eur = 'EUR';
    case Gbp = 'GBP';
    case Uah = 'UAH';
    case Pln = 'PLN';
    case Cad = 'CAD';
    case Aud = 'AUD';
    case Chf = 'CHF';
    case Jpy = 'JPY';

    /**
     * Get the human-readable label, e.g. "USD - US dollar".
     */
    public function label(): string
    {
        return $this->value.' - '.match ($this) {
            self::Usd => 'US dollar',
            self::Eur => 'Euro',
            self::Gbp => 'British pound',
            self::Uah => 'Ukrainian hryvnia',
            self::Pln => 'Polish zloty',
            self::Cad => 'Canadian dollar',
            self::Aud => 'Australian dollar',
            self::Chf => 'Swiss franc',
            self::Jpy => 'Japanese yen',
        };
    }

    public function getLabel(): string
    {
        return $this->label();
    }
}
