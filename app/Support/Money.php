<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

/**
 * Integer-cents money helpers. No floats or arbitrary-precision extensions are involved.
 */
final class Money
{
    /**
     * Convert a decimal string with at most 2 decimals (e.g. '12.5', '-3.40') to cents.
     *
     * The integer part is capped at 15 digits so the result always fits in a 64-bit int.
     *
     * @throws InvalidArgumentException When the amount is not a plain decimal with up to 2 decimals.
     */
    public static function toCents(string $amount): int
    {
        if (preg_match('/^(-?)(\d{1,15})(?:\.(\d{1,2}))?$/D', $amount, $matches) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid money amount "%s".', $amount));
        }

        $fraction = str_pad($matches[3] ?? '', 2, '0');
        $cents = ((int) $matches[2]) * 100 + (int) $fraction;

        return $matches[1] === '-' ? -$cents : $cents;
    }

    /**
     * Convert cents to a decimal string with exactly 2 decimals (e.g. -5 => '-0.05').
     */
    public static function fromCents(int $cents): string
    {
        $absolute = abs($cents);

        return sprintf(
            '%s%d.%02d',
            $cents < 0 ? '-' : '',
            intdiv($absolute, 100),
            $absolute % 100,
        );
    }
}
