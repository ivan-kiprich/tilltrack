<?php

declare(strict_types=1);

use App\Enums\DateRangePreset;

test('last 7 days is backed by last_7_days and labelled', function (): void {
    expect(DateRangePreset::from('last_7_days'))->toBe(DateRangePreset::Last7Days)
        ->and(DateRangePreset::Last7Days->label())->toBe('Last 7 days');
});
