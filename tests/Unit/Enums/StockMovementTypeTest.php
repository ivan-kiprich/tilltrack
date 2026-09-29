<?php

declare(strict_types=1);

use App\Enums\StockMovementType;

test('each movement type has its stored value, label and badge color', function (StockMovementType $type, string $value, string $label, string $color): void {
    expect(StockMovementType::from($value))->toBe($type)
        ->and($type->label())->toBe($label)
        ->and($type->getLabel())->toBe($label)
        ->and($type->getColor())->toBe($color);
})->with([
    'initial' => [StockMovementType::Initial, 'initial', 'Initial stock', 'gray'],
    'stock in' => [StockMovementType::StockIn, 'stock_in', 'Stock in', 'success'],
    'sale' => [StockMovementType::Sale, 'sale', 'Sale', 'info'],
    'void' => [StockMovementType::Void, 'void', 'Void', 'danger'],
    'refund' => [StockMovementType::Refund, 'refund', 'Refund', 'warning'],
    'adjustment' => [StockMovementType::Adjustment, 'adjustment', 'Adjustment', 'primary'],
    'import' => [StockMovementType::Import, 'import', 'Import', 'gray'],
]);
