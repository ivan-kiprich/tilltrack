<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\DateRangePreset;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Carbon\CarbonPeriod;
use Carbon\CarbonPeriodImmutable;
use Carbon\Exceptions\InvalidFormatException;
use InvalidArgumentException;

/**
 * Converts shop-local periods into half-open UTC bounds [start, end).
 */
final class ShopPeriod
{
    /**
     * Bounds of a preset; a custom range goes through forDays().
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function forPreset(DateRangePreset $preset, ?CarbonInterface $now = null): array
    {
        $timezone = ShopContext::timezone();
        $moment = $now === null ? CarbonImmutable::now($timezone) : CarbonImmutable::instance($now)->setTimezone($timezone);
        $today = $moment->startOfDay();
        $tomorrow = $today->addDay()->startOfDay();

        [$start, $end] = match ($preset) {
            DateRangePreset::Today => [$today, $tomorrow],
            DateRangePreset::Yesterday => [$today->subDay()->startOfDay(), $today],
            DateRangePreset::ThisWeek => [$today->startOfWeek(CarbonInterface::MONDAY), $tomorrow],
            DateRangePreset::Last7Days => [$today->subDays(6)->startOfDay(), $tomorrow],
            DateRangePreset::ThisMonth => [$today->startOfMonth(), $tomorrow],
            DateRangePreset::Custom => throw new InvalidArgumentException('A custom range has no fixed bounds; use forDays().'),
        };

        return [$start->utc(), $end->utc()];
    }

    /**
     * A preset as a UTC period for SalesReport; its end is exclusive (half-open [start, end)).
     */
    public static function periodForPreset(DateRangePreset $preset, ?CarbonInterface $now = null): CarbonPeriod
    {
        [$start, $end] = self::forPreset($preset, $now);

        return CarbonPeriodImmutable::create($start, $end);
    }

    /**
     * Bounds of a Y-m-d day range (both days inclusive); invalid bounds become null.
     *
     * @return array{0: CarbonImmutable|null, 1: CarbonImmutable|null}
     */
    public static function forDays(mixed $from, mixed $until): array
    {
        [$from, $until] = self::orderedDays($from, $until);

        return [
            $from === null ? null : self::startOfDay($from)?->utc(),
            $until === null ? null : self::startOfDay($until)?->addDay()->startOfDay()->utc(),
        ];
    }

    /**
     * Validate both Y-m-d days (invalid becomes null) and swap a reversed range.
     *
     * @return array{0: string|null, 1: string|null}
     */
    public static function orderedDays(mixed $from, mixed $until): array
    {
        $from = self::validDay($from);
        $until = self::validDay($until);

        if ($from !== null && $until !== null && $from > $until) {
            return [$until, $from];
        }

        return [$from, $until];
    }

    private static function validDay(mixed $value): ?string
    {
        return is_string($value) && self::startOfDay($value) !== null ? $value : null;
    }

    private static function startOfDay(string $day): ?CarbonImmutable
    {
        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $day, ShopContext::timezone());
        } catch (InvalidFormatException) {
            return null;
        }

        return $date->format('Y-m-d') === $day ? $date : null;
    }
}
