<?php

declare(strict_types=1);

use App\Enums\DateRangePreset;
use App\Settings\ShopSettings;
use App\Support\ShopPeriod;
use Carbon\CarbonImmutable;

test('last 7 days spans today and the six previous shop-local days', function (): void {
    $settings = app(ShopSettings::class);
    $settings->timezone = 'Europe/Berlin';
    $settings->save();
    app()->forgetInstance(ShopSettings::class);

    [$start, $end] = ShopPeriod::forPreset(
        DateRangePreset::Last7Days,
        CarbonImmutable::parse('2026-03-10 23:30:00', 'UTC'),
    );

    expect($start->setTimezone('Europe/Berlin')->toDateTimeString())->toBe('2026-03-05 00:00:00')
        ->and($end->setTimezone('Europe/Berlin')->toDateTimeString())->toBe('2026-03-12 00:00:00');
});
