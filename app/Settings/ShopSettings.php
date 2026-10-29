<?php

declare(strict_types=1);

namespace App\Settings;

use Spatie\LaravelSettings\Settings;

/**
 * Shop-wide settings, stored in the `settings` table under the `shop` group.
 */
final class ShopSettings extends Settings
{
    public string $shop_name;

    /** ISO 4217 currency code, e.g. "USD". */
    public string $currency;

    /** Timezone identifier, e.g. "UTC". */
    public string $timezone;

    /** Default low-stock threshold for products without their own. */
    public int $low_stock_threshold;

    public static function group(): string
    {
        return 'shop';
    }
}
