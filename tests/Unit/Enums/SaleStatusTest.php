<?php

declare(strict_types=1);

use App\Enums\SaleStatus;

test('each status has its stored value, label and badge color', function (SaleStatus $status, string $value, string $label, string $color): void {
    expect(SaleStatus::from($value))->toBe($status)
        ->and($status->label())->toBe($label)
        ->and($status->getLabel())->toBe($label)
        ->and($status->getColor())->toBe($color);
})->with([
    'completed' => [SaleStatus::Completed, 'completed', 'Completed', 'success'],
    'partially refunded' => [SaleStatus::PartiallyRefunded, 'partially_refunded', 'Partially refunded', 'warning'],
    'refunded' => [SaleStatus::Refunded, 'refunded', 'Refunded', 'gray'],
    'voided' => [SaleStatus::Voided, 'voided', 'Voided', 'danger'],
]);
