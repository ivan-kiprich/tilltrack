<?php

declare(strict_types=1);

use App\Support\Money;

test('toCents converts decimal strings exactly', function (string $amount, int $cents): void {
    expect(Money::toCents($amount))->toBe($cents);
})->with([
    ['12.50', 1250],
    ['12.5', 1250],
    ['12', 1200],
    ['0.05', 5],
    ['0', 0],
    ['-3.40', -340],
    ['-0.05', -5],
    ['99999999.99', 9999999999],
]);

test('fromCents formats with exactly two decimals', function (int $cents, string $amount): void {
    expect(Money::fromCents($cents))->toBe($amount);
})->with([
    [1250, '12.50'],
    [5, '0.05'],
    [0, '0.00'],
    [-5, '-0.05'],
    [-340, '-3.40'],
    [100, '1.00'],
]);

test('the two conversions round-trip', function (): void {
    foreach (['0.01', '19.99', '-7.10', '1000.00'] as $amount) {
        expect(Money::fromCents(Money::toCents($amount)))->toBe($amount);
    }
});

test('toCents rejects invalid input', function (string $amount): void {
    expect(fn () => Money::toCents($amount))->toThrow(InvalidArgumentException::class);
})->with(['', 'abc', '1.234', '1.', '.5', '1,50', ' 1.00', '--1', '+1.00', '1e3', "1.00\n", '1000000000000000.00']);
