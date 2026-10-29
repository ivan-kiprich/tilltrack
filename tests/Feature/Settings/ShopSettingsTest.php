<?php

declare(strict_types=1);

use App\Models\Product;
use App\Settings\ShopSettings;

test('shop settings are seeded with defaults from config', function (): void {
    $settings = app(ShopSettings::class);

    expect($settings->shop_name)->toBe(config('app.name'))
        ->and($settings->currency)->toBe('USD')
        ->and($settings->timezone)->toBe(config('app.timezone'))
        ->and($settings->low_stock_threshold)->toBe(5);
});

test('saved shop settings persist across a fresh resolve', function (): void {
    $settings = app(ShopSettings::class);
    $settings->shop_name = 'Corner Store';
    $settings->currency = 'EUR';
    $settings->timezone = 'Europe/Berlin';
    $settings->low_stock_threshold = 9;
    $settings->save();

    app()->forgetInstance(ShopSettings::class);
    $fresh = app(ShopSettings::class);

    expect($fresh)->not->toBe($settings)
        ->and($fresh->shop_name)->toBe('Corner Store')
        ->and($fresh->currency)->toBe('EUR')
        ->and($fresh->timezone)->toBe('Europe/Berlin')
        ->and($fresh->low_stock_threshold)->toBe(9);
});

test('the global low stock threshold follows shop settings', function (): void {
    expect(Product::globalLowStockThreshold())->toBe(5);

    $settings = app(ShopSettings::class);
    $settings->low_stock_threshold = 11;
    $settings->save();

    expect(Product::globalLowStockThreshold())->toBe(11);
});

test('the legacy low stock threshold config key is gone', function (): void {
    expect(config('app.low_stock_threshold'))->toBeNull();
});
