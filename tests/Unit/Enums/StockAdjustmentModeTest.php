<?php

declare(strict_types=1);

use App\Enums\StockAdjustmentMode;

test('each mode has its stored value and label', function (StockAdjustmentMode $mode, string $value, string $label): void {
    expect(StockAdjustmentMode::from($value))->toBe($mode)
        ->and($mode->label())->toBe($label)
        ->and($mode->getLabel())->toBe($label);
})->with([
    'change by' => [StockAdjustmentMode::ChangeBy, 'change_by', 'Change by (+/-)'],
    'set count' => [StockAdjustmentMode::SetCount, 'set_count', 'Set counted quantity'],
]);
