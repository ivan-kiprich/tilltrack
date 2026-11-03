<?php

declare(strict_types=1);

namespace App\Support;

use App\Settings\ShopSettings;
use DateTimeZone;
use Illuminate\Database\QueryException;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/**
 * Resolves shop-level settings with a safe fallback value when settings are unavailable.
 */
final class ShopContext
{
    private const string FALLBACK_CURRENCY = 'USD';

    public static function name(): string
    {
        try {
            return app(ShopSettings::class)->shop_name;
        } catch (MissingSettings|QueryException) {
            return (string) config('app.name');
        }
    }

    public static function currency(): string
    {
        try {
            return app(ShopSettings::class)->currency;
        } catch (MissingSettings|QueryException) {
            return self::FALLBACK_CURRENCY;
        }
    }

    public static function timezone(): string
    {
        try {
            $timezone = app(ShopSettings::class)->timezone;
        } catch (MissingSettings|QueryException) {
            return (string) config('app.timezone');
        }

        return in_array($timezone, DateTimeZone::listIdentifiers(), true)
            ? $timezone
            : (string) config('app.timezone');
    }
}
