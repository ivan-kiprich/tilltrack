<?php

declare(strict_types=1);

use App\Enums\StockAdjustmentReason;

test('each adjustment reason has its stored value, label and badge color', function (StockAdjustmentReason $reason, string $value, string $label, string $color): void {
    expect(StockAdjustmentReason::from($value))->toBe($reason)
        ->and($reason->label())->toBe($label)
        ->and($reason->getLabel())->toBe($label)
        ->and($reason->getColor())->toBe($color);
})->with([
    'damaged' => [StockAdjustmentReason::Damaged, 'damaged', 'Damaged', 'danger'],
    'lost or stolen' => [StockAdjustmentReason::LostStolen, 'lost_stolen', 'Lost / stolen', 'danger'],
    'count correction' => [StockAdjustmentReason::CountCorrection, 'count_correction', 'Count correction', 'info'],
    'other' => [StockAdjustmentReason::Other, 'other', 'Other', 'gray'],
]);
